<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 고객(휴대폰 번호)의 운영사 보관 지갑. NFT 티켓이 여기로 발행되고, 마일리지를 토큰·코인으로 바꾸면 같은 주소로 간다.
 * 체인(네트워크)마다 하나씩 둔다. 개인키는 앱 키로 암호화해 secret 열에 저장한다 (운영 단계에서는 KMS·HSM 으로 옮긴다).
 */
class CustomerWallet extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    protected $casts = ['secret' => 'encrypted'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
