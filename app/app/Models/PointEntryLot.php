<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 원장 한 줄이 어느 묶음에서 얼마를 움직였는지. */
class PointEntryLot extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'integer'];

    public function lot(): BelongsTo
    {
        return $this->belongsTo(PointLot::class, 'lot_id');
    }
}
