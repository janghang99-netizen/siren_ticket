<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 운영사 경유 티켓 양도 (선물하기).
 *  - 회원이 다른 회원에게 티켓을 넘기면 운영사가 기존 NFT 를 소각하고 받는 사람 지갑에 새로 발행한다.
 *    컨트랙트는 그대로 양도 불가(소울바운드) — 개인 간 직접 전송·외부 장터 거래는 여전히 안 된다.
 *  - 돈은 오가지 않는다. 결제·환불·쓴 마일리지·쿠폰은 처음 결제한 고객(payer_customer_id)에게 남는다.
 *  - ticket_tokens.ticket_id 유일 키를 푼다: 양도할 때마다 토큰이 하나씩 늘어난다 (이전 토큰 = 소각, 최신 토큰 = 현재).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $t) {
            $t->foreignId('payer_customer_id')->nullable()->after('customer_id')->constrained('customers')->nullOnDelete();
            $t->unsignedTinyInteger('transfer_count')->default(0)->after('status');
        });

        Schema::create('ticket_transfers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $t->foreignId('from_member_id')->constrained('members');
            $t->foreignId('to_member_id')->constrained('members');
            $t->foreignId('from_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $t->foreignId('to_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $t->foreignId('from_token_id')->nullable()->constrained('ticket_tokens')->nullOnDelete();   // 소각한 토큰
            $t->foreignId('to_token_id')->nullable()->constrained('ticket_tokens')->nullOnDelete();     // 새로 발행한 토큰
            $t->timestamp('created_at')->nullable();
            $t->index(['from_member_id', 'created_at']);
            $t->index(['to_member_id', 'created_at']);
        });

        // 외래 키가 쓸 일반 색인을 먼저 만들고 유일 키를 지운다 (MySQL 은 외래 키 열에 색인이 하나는 있어야 한다)
        Schema::table('ticket_tokens', function (Blueprint $t) {
            $t->index('ticket_id', 'ticket_tokens_ticket_id_index');
        });
        Schema::table('ticket_tokens', function (Blueprint $t) {
            $t->dropUnique('ticket_tokens_ticket_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_tokens', function (Blueprint $t) {
            $t->unique('ticket_id', 'ticket_tokens_ticket_id_unique');
        });
        Schema::table('ticket_tokens', function (Blueprint $t) {
            $t->dropIndex('ticket_tokens_ticket_id_index');
        });
        Schema::dropIfExists('ticket_transfers');
        Schema::table('tickets', function (Blueprint $t) {
            $t->dropConstrainedForeignId('payer_customer_id');
            $t->dropColumn('transfer_count');
        });
    }
};
