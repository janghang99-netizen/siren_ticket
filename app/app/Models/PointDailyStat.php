<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 포인트 하루 마감 집계와 대사 결과. */
class PointDailyStat extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['date' => 'date', 'issues' => 'array'];
}
