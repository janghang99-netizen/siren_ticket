<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 유상 포인트 원장 묶음 하나 (체인에 해시로 남는 단위) */
class PointAnchorBatch extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['status' => 'sealed', 'attempts' => 0];

    protected $casts = ['entry_count' => 'integer', 'attempts' => 'integer', 'block_number' => 'integer', 'sent_at' => 'datetime', 'confirmed_at' => 'datetime'];

    public function entries(): HasMany
    {
        return $this->hasMany(PointEntry::class, 'batch_id');
    }
}
