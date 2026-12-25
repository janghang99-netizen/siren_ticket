<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 고객 지갑을 체인(네트워크)마다 하나씩 둔다.
 * 지금까지는 고객당 한 줄이라, 네트워크를 바꾸면(테스트넷 → 메인넷) 예전 주소·개인키를 덮어썼다.
 *
 * 색인은 열 배열로 넘긴다 — 테이블 접두어(dd_)가 있는 서버에서도 이름이 맞는다.
 * MariaDB 는 DDL 이 롤백되지 않으므로, 중간에 실패한 뒤 다시 돌려도 되게 있는지 먼저 본다.
 * 새 유일 키(customer_id, network)를 먼저 만든다: customer_id 외래 키가 기대는 색인이 끊기지 않게.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('customer_wallets', ['customer_id', 'network'], 'unique')) {
            Schema::table('customer_wallets', fn (Blueprint $t) => $t->unique(['customer_id', 'network']));
        }
        if (Schema::hasIndex('customer_wallets', ['customer_id'], 'unique')) {
            Schema::table('customer_wallets', fn (Blueprint $t) => $t->dropUnique(['customer_id']));
        }
    }

    public function down(): void
    {
        if (! Schema::hasIndex('customer_wallets', ['customer_id'], 'unique')) {
            Schema::table('customer_wallets', fn (Blueprint $t) => $t->unique(['customer_id']));
        }
        if (Schema::hasIndex('customer_wallets', ['customer_id', 'network'], 'unique')) {
            Schema::table('customer_wallets', fn (Blueprint $t) => $t->dropUnique(['customer_id', 'network']));
        }
    }
};
