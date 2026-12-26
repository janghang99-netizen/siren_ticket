<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Event;
use App\Services\Benefits\BenefitService;
use App\Models\SeatSection;
use App\Models\Ticket;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TicketService
{
    /** 한 열의 좌석 수 (자동 좌석 배정용) */
    private const SEATS_PER_ROW = 20;

    /**
     * 티켓 구매. 좌석 차감은 원자적 UPDATE 하나로 — 오픈 직후 동시 접속에서도 초과판매 없음.
     * (차감한 행의 잠금은 커밋까지 유지되므로, 직후에 읽는 sold 값으로 좌석번호를 안전하게 배정한다.)
     *
     * @return Collection<int, Ticket>
     */
    public function purchase(Event $event, SeatSection $section, int $qty, string $name, string $phone, ?\Carbon\CarbonInterface $termsAgreedAt = null,
        ?int $couponIssueId = null, int $mileageUse = 0, ?\App\Models\Member $member = null, ?array $seats = null, int $pointUse = 0): Collection
    {
        if ($pointUse < 0 || ($pointUse > 0 && ! $member)) {
            throw new OrderException('포인트는 로그인한 회원만 쓸 수 있어요.', 'point_member');
        }
        if ($pointUse > 0 && ! config('siren.points.enabled')) {
            throw new OrderException('포인트 결제는 아직 준비 중이에요.', 'point_disabled');
        }
        $phone = preg_replace('/\D/', '', $phone);
        // 좌석표 공연: 팬이 고른 좌석 (열-번). 보울 공연은 지금처럼 자동 배정.
        $picked = $section->hasSeatGrid() ? $this->pickedSeats($section, $seats ?? [], $qty) : null;

        if ($section->event_id !== $event->id) {
            throw new OrderException('이 공연의 구역이 아닙니다.');
        }
        if (! $event->salesOpen()) {
            throw new OrderException('지금은 예매 기간이 아닙니다.', 'sales_closed');
        }
        if ($qty < 1 || $qty > $event->max_per_buyer) {
            throw new OrderException("한 번에 1~{$event->max_per_buyer}매까지 예매할 수 있어요.");
        }

        // 동시 접속이 몰리면 DB 가 교착(deadlock)으로 한쪽을 되돌린다 → 3번까지 다시 시도하고, 그래도 안 되면 오류 화면 대신 안내한다
        try {
        $bought = DB::transaction(function () use ($event, $section, $qty, $name, $phone, $termsAgreedAt, $couponIssueId, $mileageUse, $member, $picked, $pointUse) {
            // 1인 매수 제한: 같은 번호 또는 같은 회원 (번호를 바꿔 가며 사는 리셀 방지)
            $owned = Ticket::where('event_id', $event->id)
                ->where(fn ($q) => $q->where('holder_phone', $phone)->when($member, fn ($q) => $q->orWhere('member_id', $member->id)))
                ->where('status', '!=', 'cancelled')->lockForUpdate()->count();
            if ($owned + $qty > $event->max_per_buyer) {
                $left = max(0, $event->max_per_buyer - $owned);
                throw new OrderException("1인당 {$event->max_per_buyer}매까지예요. 이 번호로 {$left}매 더 예매할 수 있어요.", 'buyer_limit');
            }

            $claimed = SeatSection::whereKey($section->id)
                ->whereRaw('sold + blocked + ? <= capacity', [$qty])   // 판매 제외·보류 좌석은 빼고
                ->increment('sold', $qty);
            if ($claimed === 0) {
                $left = $section->fresh()->remaining();
                throw new OrderException($left > 0
                    ? "{$section->code}구역은 {$left}석만 남았어요. 수량을 줄여 주세요."
                    : "{$section->code}구역이 매진됐어요. 다른 구역을 골라 주세요.", 'sold_out');
            }

            // 좌석 번호는 이 구역에 발급된 티켓 수(취소분 포함) 다음부터 — 취소된 좌석 번호를 재사용하지 않아 중복이 없다.
            // 위 increment 가 구역 행을 잠갔으므로 같은 구역 동시 구매는 여기서 직렬화된다.
            $first = Ticket::where('seat_section_id', $section->id)->count();
            $customer = $member?->customer ?? Customer::forPhone($phone);   // 관람 후 마일리지·스탬프 대상 (PG user_id = customer_key)
            $bookingNo = 'B'.now()->format('ymd').strtoupper(Str::random(8));

            $tickets = collect(range(0, $qty - 1))->map(fn ($i) => Ticket::create([
                'ticket_no' => strtoupper($section->code.'-'.Str::random(8)),
                'booking_no' => $bookingNo,
                'event_id' => $event->id,
                'seat_section_id' => $section->id,
                'customer_id' => $customer->id,
                'member_id' => $member?->id,
                'row_no' => $picked ? $picked[$i][0] : intdiv($first + $i, self::SEATS_PER_ROW) + 1,
                'row_label' => $picked && $section->layout ? $section->rowLabel($picked[$i][0]) : null,
                'seat_no' => $picked ? $picked[$i][1] : (($first + $i) % self::SEATS_PER_ROW) + 1,
                'holder_name' => $name,
                'holder_phone' => $phone,
                'price' => $section->price,
                'paid_amount' => $section->price,
                'status' => 'paid',
                'paid_at' => now(),
                'terms_agreed_at' => $termsAgreedAt,
            ]));

            // 고른 좌석 잡기 — (구역, 열, 번) 유일 키라 같은 좌석을 두 사람이 동시에 사도 한 명만 성공한다
            if ($picked) {
                // 운영사가 막은 좌석(판매 제외·보류)은 팔지 않는다
                $blocked = DB::table('seat_blocks')->where('seat_section_id', $section->id)
                    ->where(fn ($q) => collect($picked)->each(fn ($p) => $q->orWhere(fn ($w) => $w->where('row_no', $p[0])->where('seat_no', $p[1]))))
                    ->exists();
                if ($blocked) {
                    throw new OrderException('판매하지 않는 좌석이 있어요. 좌석을 다시 골라 주세요.', 'seat_taken', 409);
                }
                try {
                    DB::table('taken_seats')->insert($tickets->map(fn (Ticket $t) => [
                        'event_id' => $event->id, 'seat_section_id' => $section->id, 'row_no' => $t->row_no, 'seat_no' => $t->seat_no,
                        'ticket_id' => $t->id, 'created_at' => now(), 'updated_at' => now(),
                    ])->all());
                } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                    throw new OrderException('방금 다른 분이 예매한 좌석이 있어요. 좌석을 다시 골라 주세요.', 'seat_taken', 409);
                }
            }

            if ($couponIssueId || $mileageUse > 0) {
                app(BenefitService::class)->applyToBooking($tickets, $customer, $event, $bookingNo, $couponIssueId, $mileageUse);
            }

            $tickets = $tickets->map->fresh();
            // 유상 포인트: 쿠폰·마일리지를 뺀 금액 안에서. 예매 한 건으로 한 번 차감하고 티켓마다 결제액 비율로 나눠 적는다
            // (티켓을 한 장만 취소해도 그 장의 몫만 돌려주기 위해). 차감이 실패하면 예매 전체가 취소된다.
            if ($pointUse > 0) {
                $payable = (int) $tickets->sum('paid_amount');
                if ($pointUse > $payable) {
                    throw new OrderException('포인트는 결제할 금액까지만 쓸 수 있어요.', 'point_over');
                }
                app(\App\Services\Points\PointLedger::class)->spend($member, $pointUse, 'ticket:'.$bookingNo);
                $share = $tickets->mapWithKeys(fn (Ticket $t) => [$t->id => (int) floor($pointUse * $t->paid_amount / $payable)])->all();
                $left = $pointUse - array_sum($share);
                foreach ($tickets as $t) {   // 내림으로 남은 몇 원은 여유가 있는 티켓에
                    $add = min($left, $t->paid_amount - $share[$t->id]);
                    $share[$t->id] += $add;
                    $left -= $add;
                }
                foreach ($tickets as $t) {
                    $t->update(['point_used' => $share[$t->id], 'paid_amount' => $t->paid_amount - $share[$t->id]]);
                }
            }

            return $tickets->map->fresh();
        }, 3);
        } catch (\Illuminate\Database\QueryException $e) {
            if (in_array((string) $e->getCode(), ['40001', '40P01'], true) || in_array($e->errorInfo[1] ?? null, [1205, 1213], true)) {
                throw new OrderException('접속이 몰려 예매를 마치지 못했어요. 결제는 되지 않았으니 다시 시도해 주세요.', 'busy', 409);
            }
            throw $e;
        }

        // 회원 티켓은 NFT 발행 (좌석 잠금이 풀린 커밋 뒤에 — 실체인은 느리거나 실패할 수 있다)
        $nft = app(\App\Services\Nft\NftTicketService::class);
        foreach ($bought as $t) {
            $nft->mint($t);
        }

        return $bought->map->fresh(['token']);
    }

    /**
     * 고른 좌석 검사: "열-번" 문자열 목록 → [[열, 번], ...] (열·번 순). 매수와 개수가 같아야 하고 격자 안이어야 한다.
     *
     * @return list<array{0:int,1:int}>
     */
    private function pickedSeats(SeatSection $section, array $seats, int $qty): array
    {
        $picked = [];
        foreach ($seats as $seat) {
            if (! is_string($seat) || ! preg_match('/^(\d{1,3})-(\d{1,3})$/', $seat, $m)) {
                throw new OrderException('좌석 정보가 올바르지 않아요. 좌석을 다시 골라 주세요.');
            }
            [$row, $no] = [(int) $m[1], (int) $m[2]];
            if (! $section->hasSeat($row, $no)) {
                throw new OrderException("{$section->code}구역에 없는 좌석이에요. 좌석을 다시 골라 주세요.");
            }
            $picked["{$row}-{$no}"] = [$row, $no];
        }
        if (count($picked) !== $qty || count($seats) !== $qty) {
            throw new OrderException("좌석을 {$qty}개 골라 주세요.", 'seat_count');
        }
        ksort($picked, SORT_NATURAL);

        return array_values($picked);
    }

    /** 운영사 티켓 취소: 전액 환불, 좌석은 다시 판매로. 입장한 티켓은 취소 불가. */
    public function cancel(Ticket $ticket): Ticket
    {
        return $this->doCancel($ticket, 'admin');
    }

    /**
     * F3 구매자 취소: 취소 수수료 규정 적용 (관람일 10일 전까지 0%, 9~7일 10%, 6~3일 20%, 2~1일 30%, 당일 불가).
     * 수수료를 뺀 금액을 환불한다.
     */
    public function cancelByBuyer(Ticket $ticket): Ticket
    {
        // 양도받은 티켓은 결제한 사람이 따로 있어 받은 사람이 취소·환불받을 수 없다 (공연이 취소되면 운영사가 결제한 분께 환불)
        if ($ticket->wasTransferred()) {
            throw new OrderException('양도받은 티켓은 취소할 수 없어요. 공연이 취소되면 결제한 분께 환불돼요.', 'transferred', 409);
        }

        return $this->doCancel($ticket, 'buyer');
    }

    /**
     * F4 공연 취소: 공연을 취소 상태로 바꾸고, 판매된 티켓을 전액 환불, 매장 주문 시간대를 닫고
     * 그 공연 시간대에 받은 매장 주문(수령 전)을 환불한다.
     *
     * @return array{tickets:int, refund:int, orders:int}
     */
    public function cancelEvent(\App\Models\Event $event, string $reason, OrderService $orders): array
    {
        if ($event->isCancelled()) {
            throw new OrderException('이미 취소된 공연이에요.', 'bad_transition', 409);
        }
        $event->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason]);
        $event->capacitySlots()->update(['is_closed' => true]);

        $tickets = 0;
        $refund = 0;
        foreach (Ticket::where('event_id', $event->id)->where('status', 'paid')->pluck('id') as $id) {
            $t = $this->doCancel(Ticket::find($id), 'admin');
            $tickets++;
            $refund += $t->refund_amount;
        }

        $count = 0;
        $slotIds = $event->capacitySlots()->pluck('id');
        foreach (\App\Models\Order::whereIn('capacity_slot_id', $slotIds)->whereIn('status', [1, 2, 3, 4])->pluck('id') as $id) {
            $count += (int) $orders->cancelForEvent(\App\Models\Order::find($id), "공연 취소: {$reason}");
        }

        return ['tickets' => $tickets, 'refund' => $refund, 'orders' => $count];
    }

    private function doCancel(Ticket $ticket, string $by): Ticket
    {
        $cancelled = DB::transaction(function () use ($ticket, $by) {
            $ticket = Ticket::with('event')->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            if ($ticket->status !== 'paid') {
                throw new OrderException($ticket->status === 'used' ? '입장한 티켓은 취소할 수 없어요.' : '이미 취소된 티켓이에요.', 'bad_transition', 409);
            }

            // 운영사 취소·공연 취소는 전액, 공연이 취소됐으면 구매자 취소도 전액
            $rate = ($by === 'admin' || $ticket->event->isCancelled()) ? 0 : $ticket->cancelFeeRate();
            if ($rate === null) {
                throw new OrderException('공연 당일에는 예매를 취소할 수 없어요.', 'cancel_closed', 409);
            }
            $fee = (int) (floor($ticket->price * $rate / 100 / 10) * 10);   // 10원 단위 절사, 정가 기준

            $ticket->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by, 'cancel_fee' => $fee]);
            // 현금은 결제한 만큼에서 수수료를 빼고 돌려주고, 쓴 마일리지·쿠폰은 혜택 원장으로 되돌린다
            // 수수료는 카드 결제분 → 포인트 → 마일리지 순으로 뺀다. 포인트는 수수료를 뺀 나머지를 원래 묶음으로 돌려준다
            // (양도된 티켓도 처음 결제한 회원의 계정으로 돌아간다).
            $pointBack = max(0, $ticket->point_used - max(0, $fee - $ticket->paid_amount));
            if ($pointBack > 0) {
                app(\App\Services\Points\PointLedger::class)->restore('ticket:'.$ticket->booking_no, $pointBack, 'ticket:'.$ticket->ticket_no.':cancel', '예매 취소');
            }
            $ticket->update(['point_refunded' => $pointBack, 'refund_amount' => app(BenefitService::class)->releaseTicket($ticket, $fee)]);
            SeatSection::whereKey($ticket->seat_section_id)->where('sold', '>', 0)->decrement('sold');
            DB::table('taken_seats')->where('ticket_id', $ticket->id)->delete();   // 좌석표 공연: 그 좌석을 다시 판매

            return $ticket;
        });
        app(\App\Services\Nft\NftTicketService::class)->burn($cancelled);   // 취소한 좌석의 NFT 소각

        return $cancelled;
    }
}
