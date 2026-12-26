<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ticket extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'price' => 'integer',
        'row_no' => 'integer',
        'seat_no' => 'integer',
        'paid_at' => 'datetime',
        'checked_in_at' => 'datetime',
        'terms_agreed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'cancel_fee' => 'integer',
        'refund_amount' => 'integer',
        'coupon_discount' => 'integer',
        'mileage_used' => 'integer',
        'point_used' => 'integer',
        'point_refunded' => 'integer',
        'paid_amount' => 'integer',
        'benefit_granted_at' => 'datetime',
        'transfer_count' => 'integer',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** NFT 티켓 (회원 예매분만). 양도하면 토큰이 새로 발행되므로 가장 최근 토큰이 지금 토큰이다 */
    public function token(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(TicketToken::class)->latestOfMany();
    }

    /** 양도 기록 (오래된 것부터) */
    public function transfers(): HasMany
    {
        return $this->hasMany(TicketTransfer::class)->orderBy('id');
    }

    /** 결제한 고객 — 양도된 티켓은 처음 결제한 고객, 아니면 지금 고객. 환불·쓴 마일리지·쿠폰이 돌아갈 곳 */
    public function payerCustomerId(): ?int
    {
        return $this->payer_customer_id ?? $this->customer_id;
    }

    public function wasTransferred(): bool
    {
        return $this->transfer_count > 0;
    }

    /**
     * 남에게 양도한 티켓은 빼기: 양도된 티켓은 지금 주인(회원)에게만 보인다.
     * (세션에 남아 있는 티켓 번호로 양도한 사람이 계속 보거나 취소·주문하지 못하게)
     */
    public function scopeNotTransferredAway($query, ?Member $member)
    {
        return $query->where(fn ($q) => $q->where('transfer_count', 0)->when($member, fn ($q) => $q->orWhere('member_id', $member->id)));
    }

    /**
     * 구매자 취소 수수료율 (소비자분쟁해결기준·공연): 관람일 10일 전까지 0%, 9~7일 전 10%,
     * 6~3일 전 20%, 2~1일 전 30%, 당일은 취소 불가(null).
     */
    public function cancelFeeRate(?\Illuminate\Support\Carbon $at = null): ?int
    {
        $at ??= now();
        $days = (int) $at->copy()->startOfDay()->diffInDays($this->event->starts_at->copy()->startOfDay(), false);

        return match (true) {
            $days >= 10 => 0,
            $days >= 7 => 10,
            $days >= 3 => 20,
            $days >= 1 => 30,
            default => null,
        };
    }

    public function statusLabel(): string
    {
        return ['paid' => '예매 완료', 'used' => '입장 완료', 'cancelled' => '취소'][$this->status] ?? $this->status;
    }

    public function getRouteKeyName(): string
    {
        return 'ticket_no';
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(SeatSection::class, 'seat_section_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function seatLabel(): string
    {
        return "{$this->section->code}구역 {$this->rowName()}열 {$this->seat_no}번";
    }

    /** 열 이름 — 좌석 리스트의 A·B 같은 이름이 있으면 그것, 없으면 숫자 */
    public function rowName(): string
    {
        return $this->row_label ?? (string) $this->row_no;
    }
}
