<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 유상 포인트 계정 (회원당 하나). 잔액은 PointLedger 로만 바꾼다. */
class PointAccount extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['balance' => 'integer', 'last_seq' => 'integer'];

    // DB 기본값과 같게 — 방금 만든 모델에서도 상태·잔액이 바로 읽히도록
    protected $attributes = ['balance' => 0, 'last_seq' => 0, 'status' => 'active'];

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function lots(): HasMany
    {
        return $this->hasMany(PointLot::class, 'account_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(PointEntry::class, 'account_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
