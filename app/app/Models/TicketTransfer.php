<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 티켓 양도 기록 한 줄 — 추가만 한다. TicketTransferService::transfer 로만 쓴다. */
class TicketTransfer extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['created_at' => 'datetime'];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function fromMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'from_member_id');
    }

    public function toMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'to_member_id');
    }

    public function fromToken(): BelongsTo
    {
        return $this->belongsTo(TicketToken::class, 'from_token_id');
    }

    public function toToken(): BelongsTo
    {
        return $this->belongsTo(TicketToken::class, 'to_token_id');
    }
}
