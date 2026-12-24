<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Member;
use App\Models\Ticket;
use App\Models\TicketTransfer;
use App\Services\Benefits\SmsSender;
use App\Services\Nft\NftTicketService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 운영사 경유 티켓 양도 (선물하기).
 *  - 회원 → 회원만. 받는 사람을 운영사가 확인하고, 기존 NFT 를 소각한 뒤 받는 사람 지갑에 새로 발행한다.
 *    (컨트랙트는 양도 불가 그대로 — 개인 간 직접 전송·외부 장터 거래는 안 된다)
 *  - 돈은 오가지 않는다(무상 양도). 웃돈 거래를 중개하지 않는다.
 *  - 규칙(config siren.ticket_transfer): 티켓당 양도 횟수, 공연 시작 몇 시간 전까지, 받는 사람도 1인 매수 제한 적용.
 *  - 환불: 양도받은 사람은 취소할 수 없다. 운영사 취소·공연 취소의 환불과 쓴 마일리지·쿠폰은 처음 결제한 고객에게 돌아간다.
 */
class TicketTransferService
{
    public function __construct(private NftTicketService $nft) {}

    public static function enabled(): bool
    {
        return (bool) config('siren.ticket_transfer.enabled');
    }

    /** 이 티켓을 지금 이 회원이 양도할 수 없는 이유. 양도할 수 있으면 null */
    public function blockedReason(Ticket $ticket, Member $from): ?string
    {
        $ticket->loadMissing('event');
        $max = (int) config('siren.ticket_transfer.max_per_ticket');
        $hours = (int) config('siren.ticket_transfer.cutoff_hours');

        return match (true) {
            ! self::enabled() => '지금은 티켓 양도를 받지 않아요.',
            $ticket->member_id !== $from->id => '내 티켓만 양도할 수 있어요.',
            $ticket->status === 'used' => '입장한 티켓은 양도할 수 없어요.',
            $ticket->status !== 'paid' => '취소된 티켓은 양도할 수 없어요.',
            $ticket->event->isCancelled() => '취소된 공연의 티켓은 양도할 수 없어요.',
            $ticket->transfer_count >= $max => $max === 1 ? '양도받은 티켓은 다시 양도할 수 없어요.' : "티켓은 {$max}번까지만 양도할 수 있어요.",
            now()->gte($ticket->event->starts_at->copy()->subHours($hours)) => "공연 시작 {$hours}시간 전까지만 양도할 수 있어요.",
            default => null,
        };
    }

    /** 받는 사람 찾기 (휴대폰 번호 또는 이메일). 없는 회원·본인·잠긴 계정은 거절 */
    public function findRecipient(Member $from, string $identifier): Member
    {
        $to = Member::findByIdentifier($identifier);
        if (! $to) {
            throw new OrderException('가입한 회원을 찾지 못했어요. 받는 분이 먼저 회원가입을 해야 해요.', 'recipient_not_found');
        }
        if ($to->id === $from->id) {
            throw new OrderException('나에게는 양도할 수 없어요.', 'recipient_self');
        }
        if ($to->isLocked()) {
            throw new OrderException('지금은 이 회원에게 양도할 수 없어요.', 'recipient_locked');
        }

        return $to;
    }

    /** 양도. 좌석·가격·티켓 번호는 그대로, 주인(회원·고객 지갑)과 NFT 만 바뀐다. */
    public function transfer(Ticket $ticket, Member $from, Member $to): TicketTransfer
    {
        $record = DB::transaction(function () use ($ticket, $from, $to) {
            $ticket = Ticket::with('event')->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            if ($reason = $this->blockedReason($ticket, $from)) {
                throw new OrderException($reason, 'transfer_blocked', 409);
            }
            if ($to->id === $from->id) {
                throw new OrderException('나에게는 양도할 수 없어요.', 'recipient_self');
            }

            // 받는 사람도 1인 매수 제한 (여러 계정으로 사서 한 사람에게 몰아 주는 것 방지)
            $event = $ticket->event;
            $owned = Ticket::where('event_id', $event->id)->where('status', '!=', 'cancelled')
                ->where(fn ($q) => $q->where('member_id', $to->id)->orWhere('holder_phone', $to->phone))
                ->lockForUpdate()->count();
            if ($owned + 1 > $event->max_per_buyer) {
                throw new OrderException("받는 분이 이 공연 티켓을 이미 {$owned}매 갖고 있어요. 1인당 {$event->max_per_buyer}매까지예요.", 'buyer_limit');
            }

            $toCustomer = $to->customer ?? Customer::forMember($to);
            if (! $to->customer_id) {
                $to->forceFill(['customer_id' => $toCustomer->id])->save();
            }
            $fromCustomerId = $ticket->customer_id;

            $ticket->update([
                'member_id' => $to->id,
                'customer_id' => $toCustomer->id,
                'payer_customer_id' => $ticket->payer_customer_id ?? $fromCustomerId,   // 결제·환불은 처음 결제한 고객 기준
                'holder_name' => $to->name,
                'holder_phone' => $to->phone,
                'transfer_count' => $ticket->transfer_count + 1,
            ]);

            return TicketTransfer::create([
                'ticket_id' => $ticket->id, 'from_member_id' => $from->id, 'to_member_id' => $to->id,
                'from_customer_id' => $fromCustomerId, 'to_customer_id' => $toCustomer->id,
            ]);
        });

        // NFT: 기존 토큰 소각 → 받는 사람 지갑에 새 토큰 (커밋 뒤에 — 실체인은 느리거나 실패할 수 있고, 실패해도 양도는 유효하다)
        [$old, $new] = $this->nft->reissue($ticket->fresh());
        $record->update(['from_token_id' => $old?->id, 'to_token_id' => $new?->id]);

        $this->notify($record, $from, $to);

        return $record->fresh();
    }

    /** 받는 사람에게 문자 알림 (번호가 있을 때만). 문자가 실패해도 양도는 끝난 것이다. */
    private function notify(TicketTransfer $record, Member $from, Member $to): void
    {
        $phone = $to->customer?->smsPhone() ?? ($to->phone_verified_at ? $to->phone : null);
        if (! $phone) {
            return;
        }
        try {
            $t = $record->ticket()->with('event', 'section')->first();
            app(SmsSender::class)->send($phone, "[SIREN] {$from->maskedName()}님이 {$t->event->artist} {$t->seatLabel()} 티켓을 양도했어요. 내 티켓에서 확인하세요.");
        } catch (Throwable $e) {
            report($e);
        }
    }
}
