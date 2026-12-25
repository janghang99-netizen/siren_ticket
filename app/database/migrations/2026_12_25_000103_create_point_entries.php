<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 포인트 원장 — 추가만 한다(고치거나 지우지 않는다. 정정은 반대 기록으로).
 * 계정마다 순번(seq)과 해시 체인을 따로 둔다: 전 회원이 한 줄로 서지 않는다.
 * idem_key 는 필수·유일 — 같은 충전·같은 주문의 차감·같은 취소의 복구는 한 번만 기록된다.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('point_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('point_accounts')->restrictOnDelete();
            $t->unsignedBigInteger('seq');
            $t->string('type', 20);                              // charge / spend / restore / refund / refund_revert / expire / adjust
            $t->bigInteger('amount');                            // 늘면 +, 줄면 −
            $t->unsignedBigInteger('balance_after');
            $t->string('idem_key', 120)->unique();
            $t->string('subject', 80)->nullable();               // 주문번호·티켓번호·충전번호
            $t->unsignedBigInteger('reversal_of')->nullable();   // 복구·정정이 가리키는 원래 행
            $t->unsignedBigInteger('actor_id')->nullable();      // 관리자가 한 일이면 그 계정
            $t->string('reason', 200)->nullable();
            $t->char('salt', 32);                                // 체인에 올릴 잎 해시에서 금액을 추측하지 못하게
            $t->char('prev_hash', 64)->nullable();
            $t->char('row_hash', 64);
            $t->unsignedBigInteger('batch_id')->nullable();      // 체인에 묶어 올린 배치 (아직이면 null)
            $t->dateTime('created_at');
            $t->unique(['account_id', 'seq']);
            $t->index(['batch_id']);
            $t->index(['type', 'created_at']);
            $t->index(['reversal_of']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('point_entries');
    }
};
