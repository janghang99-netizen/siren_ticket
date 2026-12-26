<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PointRefund extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'integer', 'fee' => 'integer', 'payout' => 'integer',
        'breakdown' => 'array', 'bank_account' => 'encrypted', 'processed_at' => 'datetime',
    ];

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function statusLabel(): string
    {
        return ['requested' => '입금 대기', 'paid' => '입금 완료', 'rejected' => '반려', 'withdrawn' => '신청 취소'][$this->status] ?? $this->status;
    }

    /** 화면 표시용: 끝 4자리만 */
    public function maskedAccount(): string
    {
        $n = (string) $this->bank_account;

        return $n === '' ? '' : str_repeat('*', max(0, mb_strlen($n) - 4)).mb_substr($n, -4);
    }
}
