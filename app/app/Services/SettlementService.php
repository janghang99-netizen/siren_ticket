<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Settlement;
use App\Models\SettlementAdjustment;
use App\Models\Vendor;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 입점업체 정산 (입점계약 제7조).
 *  - 대상: 기간 안에 수령완료(=구매확정)된 주문. 묶인 주문은 정산완료(6)로 바뀌고 다시 묶이지 않는다.
 *  - 매출 = 판매액(할인 전). 운영사 쿠폰·마일리지 사용분은 운영사가 대신 내므로 매출에 그대로 포함된다.
 *  - 업체 쿠폰 = 업체가 발행한 쿠폰 할인액 (업체 부담), 적립금 = 업체가 상품에 건 마일리지 (업체 부담, 원본 go_money sum(point))
 *  - 수수료 = round((판매액 − 업체 쿠폰) × 주문 시점 매장 수수료율), 부가세 = round(수수료 × 10%)
 *  - 공제 = 차기 정산 공제 항목(정산 후 환불분 등). 지급액이 음수가 되면 0원으로 하고 남은 공제는 다음 정산으로 이월
 *  - 지급액 = 매출 − 업체 쿠폰 − 수수료 − 부가세 − 적립금 − 공제, 지급예정일 = 정산 종료일 + 업체 지급일수
 */
class SettlementService
{
    /**
     * 원샷 판매자 정산 대기목록 (원본 admin/go_money.php mode=seller) — 업체별 수령완료·정산서 없는 주문 합계.
     *  정산 처리([정산완료] = generate(주문일 기준, 업체))로 묶일 주문과 같은 기준으로 센다. 원본에서 옮겨 온 수령완료 주문도 포함(원샷은 원본 화면과 같게).
     *
     * @return Collection<int, array{vendor:Vendor, count:int, gross:int, coupon:int, mileage:int, commission:int, vat:int, payout:int, first:string, last:string}>
     */
    public function pendingByVendor(?string $from = null, ?string $to = null, ?int $vendorId = null): Collection
    {
        return PgSettlementService::whereDue($this->oneshotQuery($from, $to, $vendorId))   // 정산예정일이 지난 주문만
            ->get()->filter(fn (Order $o) => $o->store?->vendor_id)
            ->groupBy(fn (Order $o) => $o->store->vendor_id)
            ->map(fn (Collection $g, $vid) => $this->pendingRow($g, (int) $vid))
            ->filter(fn ($r) => $r['vendor'])->sortBy(fn ($r) => $r['vendor']->name)->values();
    }

    /** 주간 정산 첫 회의 끝 날짜 — 이 날까지 밀린 주문은 주로 쪼개지 않고 '첫 정산분' 한 줄 (원본 $wk_first_end) */
    public const FIRST_BUNDLE_END = '2026-11-20';

    /** 이번 주에 정산할 끝 날짜 = 이번 주 월요일의 10일 전 금요일 (카드 확정 10일, 원본 $wk2_fri). 예: 12/7(월) → 11/27(금) */
    public static function weeklyCutoff(?CarbonInterface $today = null): string
    {
        return Carbon::parse($today ?? now())->startOfWeek(CarbonInterface::MONDAY)->subDays(10)->toDateString();
    }

    /**
     * 정산 기간별 대기목록 (원본 go_money.php 2026-11-26·12-03 $wk_bucket) — 업체 × 정산 기간 한 줄.
     *  - 첫 정산분: 지난 정산완료 주문의 마지막 주문일 다음 날 ~ 11-20 한 줄. 그 뒤는 토~금 한 주에 한 줄, weeklyCutoff() 까지만.
     *  - 지난 정산보다 오래된 미정산 주문은 줄에 넣지 않고 old 로 따로 알린다.
     *  - 한 업체에 줄이 여럿이면 가장 오래된 줄(is_first)만 [정산완료] — 카드 정산 기간이 앞 정산에 이어지기 때문.
     *
     * @return array{rows:Collection, old:Collection} rows = pendingByVendor 줄 + start(?Y-m-d)·end·is_first
     */
    public function pendingByWeek(?int $vendorId = null): array
    {
        $rows = collect();
        $old = collect();
        $groups = PgSettlementService::whereDue($this->oneshotQuery(null, self::weeklyCutoff(), $vendorId))
            ->get()->filter(fn (Order $o) => $o->store?->vendor_id)->groupBy(fn (Order $o) => $o->store->vendor_id);

        foreach (Vendor::whereIn('id', $groups->keys())->orderBy('name')->get() as $vendor) {
            $prev = Order::whereHas('store', fn ($q) => $q->where('vendor_id', $vendor->id))->where('status', OrderStatus::Settled->value)->max('created_at');
            $firstFrom = $prev ? Carbon::parse($prev)->addDay()->toDateString() : null;
            [$late, $in] = $groups[$vendor->id]->partition(fn (Order $o) => $firstFrom
                && $o->created_at->toDateString() <= self::FIRST_BUNDLE_END && $o->created_at->toDateString() < $firstFrom);
            if ($late->isNotEmpty()) {
                $old->push(['before' => Carbon::parse($firstFrom)->subDay()->toDateString()] + $this->pendingRow($late, $vendor->id));
            }
            // 주문일이 속한 주의 금요일로 묶는다. 첫 정산분 끝보다 이르면 그 날로 올린다
            $weeks = $in->groupBy(fn (Order $o) => max(self::FIRST_BUNDLE_END,
                $o->created_at->copy()->addDays((12 - $o->created_at->dayOfWeek) % 7)->toDateString()))->sortKeys();
            foreach ($weeks->keys() as $i => $end) {
                $start = $end <= self::FIRST_BUNDLE_END ? $firstFrom : Carbon::parse($end)->subDays(6)->toDateString();
                $rows->push(['start' => $start, 'end' => $end, 'is_first' => $i === 0] + $this->pendingRow($weeks[$end], $vendor->id));
            }
        }

        return ['rows' => $rows, 'old' => $old];
    }

    /** 대기목록 한 줄의 금액 (주문 묶음 → 합계) */
    private function pendingRow(Collection $g, int $vid): array
    {
        $gross = (int) $g->sum('total_amount');
        $coupon = (int) $g->sum(fn (Order $o) => $o->coupon_funded_by === 'vendor' ? $o->coupon_discount : 0);
        $mileage = (int) $g->sum('mileage_earn');
        $commission = (int) $g->sum(fn (Order $o) => $o->commission());
        $vat = (int) round($commission * (float) Setting::get('commission_vat_rate') / 100);

        return ['vendor' => Vendor::find($vid), 'count' => $g->count(), 'gross' => $gross, 'coupon' => $coupon, 'mileage' => $mileage,
            'commission' => $commission, 'vat' => $vat, 'payout' => $gross - $coupon - $commission - $vat - $mileage,
            'first' => $g->min('created_at')->toDateString(), 'last' => $g->max('created_at')->toDateString()];
    }

    /**
     * 정산예정일이 아직 안 된 수령완료 주문 — 업체별 줄 수(상품 줄)·금액·가장 빠른 정산예정일 (원본 sp_notdue_list). 대기목록에서 빠지고 안내만 한다.
     *
     * @return Collection<int, array{vendor:Vendor, count:int, orders:int, amount:int, first_due:string}>
     */
    public function notDueByVendor(?string $from = null, ?string $to = null, ?int $vendorId = null): Collection
    {
        return PgSettlementService::whereNotDue($this->oneshotQuery($from, $to, $vendorId))->withCount('items')
            ->get()->filter(fn (Order $o) => $o->store?->vendor_id)
            ->groupBy(fn (Order $o) => $o->store->vendor_id)
            ->map(fn (Collection $g, $vid) => ['vendor' => Vendor::find($vid), 'count' => (int) $g->sum('items_count'), 'orders' => $g->count(),
                'amount' => (int) $g->sum('total_amount'), 'first_due' => $g->map(fn (Order $o) => PgSettlementService::orderDueOn($o))->min()])
            ->filter(fn ($r) => $r['vendor'])->sortBy(fn ($r) => $r['vendor']->name)->values();
    }

    /** 원샷 판매자 정산이 보는 주문: 수령완료·정산서 없음(원본에서 옮겨 온 주문 포함), 주문일 기간 */
    private function oneshotQuery(?string $from, ?string $to, ?int $vendorId = null): \Illuminate\Database\Eloquent\Builder
    {
        return Order::with('store:id,vendor_id')
            ->where('status', OrderStatus::PickedUp->value)->whereNull('settlement_id')
            ->when($vendorId, fn ($q) => $q->whereHas('store', fn ($s) => $s->where('vendor_id', $vendorId)))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from.' 00:00:00'))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to.' 23:59:59'));
    }

    /**
     * @param  string  $dateField  기간 기준: picked_up_at(수령일, 기본·자동 정산) / created_at(주문일, 원샷 판매자 정산)
     * @param  bool  $dueOnly  원샷 판매자 정산: 정산예정일이 지난 주문만(대기목록에 보인 주문만 정산), 원본에서 옮겨 온 수령완료 주문도 포함.
     *                         끄면(기간 정산·자동 정산) 옮겨 온 주문은 빠진다.
     * @return Collection<int, Settlement> 새로 만든 정산서 (대상 없으면 빈 컬렉션)
     */
    public function generate(CarbonInterface $from, CarbonInterface $to, ?int $vendorId = null, string $dateField = 'picked_up_at', bool $dueOnly = false): Collection
    {
        $dateField = $dateField === 'created_at' ? 'created_at' : 'picked_up_at';
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();
        if ($start->gt($end)) {
            throw new OrderException('정산 시작일이 종료일보다 늦어요.');
        }
        $vatRate = (float) Setting::get('commission_vat_rate');

        return DB::transaction(function () use ($start, $end, $vendorId, $vatRate, $dateField, $dueOnly) {
            $orders = Order::with('store:id,vendor_id')
                ->where('status', OrderStatus::PickedUp->value)
                ->whereNull('settlement_id')
                ->when(! $dueOnly, fn ($q) => $q->whereNull('imported_from'))   // 기간·자동 정산: 원본에서 옮겨 온 주문은 원본 정산 기록을 따른다
                ->whereBetween($dateField, [$start, $end])
                ->when($dueOnly, fn ($q) => PgSettlementService::whereDue($q))
                ->when($vendorId, fn ($q) => $q->whereHas('store', fn ($s) => $s->where('vendor_id', $vendorId)))
                ->lockForUpdate()
                ->get()
                ->filter(fn (Order $o) => $o->store?->vendor_id);

            return $orders->groupBy(fn (Order $o) => $o->store->vendor_id)->map(function (Collection $group, $vid) use ($start, $end, $vatRate) {
                $vendor = Vendor::findOrFail($vid);
                $gross = (int) $group->sum('total_amount');
                $vendorCoupon = (int) $group->sum(fn (Order $o) => $o->coupon_funded_by === 'vendor' ? $o->coupon_discount : 0);
                $mileageEarn = (int) $group->sum('mileage_earn');
                $commission = (int) $group->sum(fn (Order $o) => $o->commission());   // 업체 쿠폰을 뺀 금액에 수수료
                $vat = (int) round($commission * $vatRate / 100);

                $adjustments = SettlementAdjustment::where('vendor_id', $vid)->whereNull('settlement_id')->lockForUpdate()->get();
                $deduction = (int) $adjustments->sum('amount');
                $payout = $gross - $vendorCoupon - $commission - $vat - $mileageEarn - $deduction;
                $carry = 0;
                if ($payout < 0) {          // 공제가 이번 지급액보다 크면 0원 지급, 나머지는 다음 정산으로
                    $carry = -$payout;
                    $deduction -= $carry;
                    $payout = 0;
                }

                $refunds = Order::whereHas('store', fn ($q) => $q->where('vendor_id', $vid))
                    ->where('status', OrderStatus::Refunded->value)
                    ->whereNull('imported_from')
                    ->whereBetween('refunded_at', [$start, $end]);

                $settlement = Settlement::create([
                    'vendor_id' => $vid,
                    'period_start' => $start->toDateString(),
                    'period_end' => $end->toDateString(),
                    'order_count' => $group->count(),
                    'gross_amount' => $gross,
                    'coupon_vendor_amount' => $vendorCoupon,
                    'mileage_earn_amount' => $mileageEarn,
                    'platform_benefit_amount' => (int) $group->sum(fn (Order $o) => $o->platformBenefit()),
                    'commission_amount' => $commission,
                    'commission_vat' => $vat,
                    'deduction_amount' => $deduction,
                    'payout_amount' => $payout,
                    'refund_count' => (clone $refunds)->count(),
                    'refund_amount' => (int) (clone $refunds)->sum('total_amount'),
                    'status' => 'pending',
                    'payout_due_on' => $end->copy()->addDays($vendor->payout_delay_days)->toDateString(),
                ]);

                SettlementAdjustment::whereIn('id', $adjustments->pluck('id'))->update(['settlement_id' => $settlement->id]);
                if ($carry > 0) {
                    SettlementAdjustment::create(['vendor_id' => $vid, 'amount' => $carry, 'reason' => "정산 #{$settlement->id}에서 다 공제하지 못한 금액 이월"]);
                }

                Order::whereIn('id', $group->pluck('id'))->update([
                    'settlement_id' => $settlement->id,
                    'status' => OrderStatus::Settled->value,
                    'settled_at' => now(),
                ]);

                return $settlement;
            })->values();
        });
    }

    /**
     * 자동 정산 (매일 새벽 스케줄러). 오늘이 정산일인 승인 업체만, 직전 정산 다음 날 ~ 어제 분을 정산한다.
     *
     * @return Collection<int, Settlement>
     */
    public function runDue(?CarbonInterface $today = null): Collection
    {
        $today = Carbon::parse($today ?? now())->startOfDay();
        $yesterday = $today->copy()->subDay();
        $made = collect();

        foreach (Vendor::where('state', 'approved')->get() as $vendor) {
            $last = $vendor->settlements()->max('period_end');
            $lastEnd = $last ? Carbon::parse($last) : null;
            if (! $vendor->isSettlementDay($today, $lastEnd)) {
                continue;
            }
            $from = $lastEnd ? $lastEnd->copy()->addDay() : $today->copy()->subDays(62);
            if ($from->gt($yesterday)) {
                continue;
            }
            $made = $made->merge($this->generate($from, $yesterday, $vendor->id));
        }

        return $made;
    }

    public function markPaid(Settlement $settlement): Settlement
    {
        if ($settlement->status === 'paid') {
            throw new OrderException('이미 지급 처리된 정산서예요.', 'already_paid', 409);
        }
        $settlement->update(['status' => 'paid', 'paid_at' => now()]);

        return $settlement;
    }

    /** C9 수수료 세금계산서 발행 표시 (실제 발행은 홈택스/ERP) */
    public function markTaxInvoice(Settlement $settlement): Settlement
    {
        $settlement->update(['tax_invoice_issued_at' => $settlement->tax_invoice_issued_at ? null : now()]);

        return $settlement;
    }

    /** C8 업체 이의제기 — 정산서 발행 후 30일 이내 1회 */
    public function dispute(Settlement $settlement, string $message): Settlement
    {
        if (! $settlement->canDispute()) {
            throw new OrderException('이의제기는 정산서 발행 후 30일 안에 한 번만 할 수 있어요.', 'dispute_closed', 409);
        }
        $settlement->update(['dispute_message' => $message, 'disputed_at' => now()]);

        return $settlement;
    }

    public function replyDispute(Settlement $settlement, string $reply): Settlement
    {
        if (! $settlement->disputed_at) {
            throw new OrderException('이의제기가 없는 정산서예요.');
        }
        $settlement->update(['dispute_reply' => $reply, 'dispute_replied_at' => now()]);

        return $settlement;
    }
}
