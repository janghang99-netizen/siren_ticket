<?php

namespace App\Services\Points;

use App\Models\Member;
use App\Models\PointEntryLot;
use App\Models\PointLot;
use App\Models\PointRefund;
use App\Services\OrderException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 유상 포인트 환급. 신청하면 바로 원장에서 빼 두고(다시 쓰지 못하게), 운영사가 계좌로 입금한 뒤 완료 처리한다.
 * 거절·철회하면 뺐던 포인트를 원래 충전 건으로 되돌린다.
 *
 * 수수료는 충전 건마다 따로 계산한다 (config siren.points.refund):
 *  - 충전하고 free_days 안이면 남은 금액은 수수료 없음 (전자상거래법 제17조 청약철회 7일 — 공정위 2025-09-16 보도자료: 7일 이내 환불수수료 부과 불가)
 *  - 그 충전 건의 free_used_percent(소액은 free_used_percent_small) 이상을 썼으면 남은 금액은 수수료 없음
 *  - 그 밖에는 fee_percent, 충전 건이 large_amount 를 넘으면 fee_percent_large (신유형 상품권 표준약관 제5조 제5항의 90%·95% 와 같은 숫자)
 *  사용 비율 기준 60%·80% 는 같은 표준약관 제7조 제2항의 숫자다.
 * 운영사 사정(서비스 종료·결함)으로 돌려줄 때는 $waiveFee 로 수수료 없이 처리한다.
 */
class PointRefundService
{
    public function __construct(private PointLedger $ledger) {}

    /**
     * 지금 이 금액을 환급하면 얼마를 받는지 (기록은 하지 않는다).
     *
     * @return array{amount:int, fee:int, payout:int, lines:list<array<string,mixed>>}
     */
    public function quote(Member $member, int $amount, bool $waiveFee = false): array
    {
        $account = $this->ledger->account($member);
        $lots = PointLot::where('account_id', $account->id)->where('status', 'active')->where('remaining', '>', 0)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByRaw('case when expires_at is null then 1 else 0 end')->orderBy('expires_at')->orderBy('id')->get();
        $left = $amount;
        $takes = [];
        foreach ($lots as $lot) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, $lot->remaining);
            $takes[$lot->id] = $take;
            $left -= $take;
        }
        if ($amount < 1 || $left > 0) {
            throw new OrderException('환급할 수 있는 포인트보다 많아요.', 'point_short', 409);
        }

        return $this->price($lots->keyBy('id'), $takes, [], $waiveFee);
    }

    /** 환급 신청. 계좌는 암호화해서 저장한다. */
    public function request(Member $member, int $amount, string $bankName, string $bankAccount, string $bankHolder, bool $waiveFee = false): PointRefund
    {
        return DB::transaction(function () use ($member, $amount, $bankName, $bankAccount, $bankHolder, $waiveFee) {
            $account = \App\Models\PointAccount::whereKey($this->ledger->account($member)->id)->lockForUpdate()->firstOrFail();
            if (PointRefund::where('account_id', $account->id)->where('status', 'requested')->exists()) {
                throw new OrderException('처리 중인 환급 신청이 있어요. 끝난 뒤에 다시 신청해 주세요.', 'refund_pending', 409);
            }
            $no = 'RF'.now()->format('ymd').strtoupper(Str::random(8));
            $entry = $this->ledger->refund($member, $amount, $no, $waiveFee ? '운영사 사정 환급' : '회원 환급 신청');
            $moves = PointEntryLot::where('entry_id', $entry->id)->pluck('amount', 'lot_id');   // 음수
            $takes = $moves->map(fn ($a) => -$a)->all();
            $lots = PointLot::whereIn('id', array_keys($takes))->get()->keyBy('id');
            $q = $this->price($lots, $takes, $takes, $waiveFee);
            if ($q['payout'] < 1) {
                throw new OrderException('수수료를 빼면 돌려받을 금액이 없어요.', 'refund_zero', 422);
            }

            return PointRefund::create([
                'request_no' => $no, 'account_id' => $account->id, 'member_id' => $member->id,
                'amount' => $amount, 'fee' => $q['fee'], 'payout' => $q['payout'], 'status' => 'requested', 'breakdown' => $q['lines'],
                'bank_name' => $bankName, 'bank_account' => preg_replace('/[^0-9-]/', '', $bankAccount), 'bank_holder' => $bankHolder,
                'entry_id' => $entry->id,
            ]);
        });
    }

    /** 운영사: 계좌로 입금한 뒤 완료 처리 */
    public function markPaid(PointRefund $refund, int $actorId, ?string $memo = null): PointRefund
    {
        return $this->close($refund, 'paid', $actorId, $memo, false);
    }

    /** 운영사: 반려 → 포인트를 되돌린다 */
    public function reject(PointRefund $refund, int $actorId, ?string $memo = null): PointRefund
    {
        return $this->close($refund, 'rejected', $actorId, $memo, true);
    }

    /** 회원: 입금 전에 신청을 거둔다 → 포인트를 되돌린다 */
    public function withdraw(PointRefund $refund): PointRefund
    {
        return $this->close($refund, 'withdrawn', null, null, true);
    }

    private function close(PointRefund $refund, string $status, ?int $actorId, ?string $memo, bool $revert): PointRefund
    {
        return DB::transaction(function () use ($refund, $status, $actorId, $memo, $revert) {
            $refund = PointRefund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($refund->status !== 'requested') {
                throw new OrderException('이미 처리된 환급 신청이에요.', 'bad_transition', 409);
            }
            if ($revert) {
                $this->ledger->refundRevert($refund->request_no, $actorId, $status === 'rejected' ? '환급 반려' : '환급 신청 취소');
            }
            $refund->update([
                'status' => $status, 'processed_by' => $actorId, 'processed_at' => now(),
                'memo' => $memo === null ? null : mb_substr($memo, 0, 200),
                'bank_account' => $revert ? null : $refund->bank_account,   // 입금하지 않을 계좌번호는 남기지 않는다
            ]);

            return $refund;
        });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, PointLot>  $lots
     * @param  array<int,int>  $takes  묶음 id => 이번에 빼는 금액
     * @param  array<int,int>  $already  이미 묶음에서 뺀 금액 (신청 직후 계산할 때 — 빼기 전 잔량으로 되돌려 본다)
     */
    private function price($lots, array $takes, array $already, bool $waiveFee): array
    {
        $cfg = config('siren.points.refund');
        // 묶음별 실제 사용액 = 사용 − 취소 복구 (환급·소멸은 '사용'이 아니다)
        // (테이블 이름을 날 SQL 에 쓰지 않는다 — 접두어가 붙는 DB 에서 깨진다)
        $used = PointEntryLot::whereIn('lot_id', array_keys($takes))
            ->whereIn('entry_id', \App\Models\PointEntry::whereIn('type', ['spend', 'restore'])->select('id'))
            ->groupBy('lot_id')->selectRaw('lot_id, sum(amount) as s')->pluck('s', 'lot_id');
        $lines = [];
        $fee = 0;
        foreach ($takes as $lotId => $take) {
            $lot = $lots[$lotId];
            $spent = max(0, -(int) ($used[$lotId] ?? 0));
            $threshold = $lot->granted <= (int) $cfg['small_amount'] ? (int) $cfg['free_used_percent_small'] : (int) $cfg['free_used_percent'];
            $rule = match (true) {
                $waiveFee => 'operator',
                $lot->created_at->gte(now()->subDays((int) $cfg['free_days'])) => 'in_period',
                $spent * 100 >= $lot->granted * $threshold => 'mostly_used',
                default => 'fee',
            };
            $percent = $lot->granted > (int) $cfg['large_amount'] ? (int) $cfg['fee_percent_large'] : (int) $cfg['fee_percent'];
            $f = $rule === 'fee' ? (int) (floor($take * $percent / 100 / 10) * 10) : 0;   // 10원 단위 절사
            $fee += $f;
            $lines[] = ['lot_id' => $lotId, 'charged_at' => $lot->created_at->format('Y-m-d'), 'granted' => $lot->granted, 'spent' => $spent, 'take' => $take, 'rule' => $rule, 'fee' => $f];
        }
        $amount = array_sum($takes);

        return ['amount' => $amount, 'fee' => $fee, 'payout' => $amount - $fee, 'lines' => $lines];
    }
}
