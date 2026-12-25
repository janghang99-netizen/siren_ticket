<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** 포인트 원장 한 줄. 추가만 한다 — 고치거나 지우려 하면 예외. (체인에 묶을 때 batch_id 만 채운다.) */
class PointEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'integer', 'balance_after' => 'integer', 'seq' => 'integer', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $e) {
            if (array_diff(array_keys($e->getDirty()), ['batch_id']) !== []) {
                throw new LogicException('포인트 원장은 고칠 수 없습니다. 정정은 반대 기록으로 남기세요.');
            }
        });
        static::deleting(fn () => throw new LogicException('포인트 원장은 지울 수 없습니다.'));
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PointAccount::class, 'account_id');
    }

    public function lots(): HasMany
    {
        return $this->hasMany(PointEntryLot::class, 'entry_id');
    }
}
