<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 포인트 묶음 — 충전 한 건. */
class PointLot extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['granted' => 'integer', 'remaining' => 'integer', 'expires_at' => 'datetime'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(PointAccount::class, 'account_id');
    }
}
