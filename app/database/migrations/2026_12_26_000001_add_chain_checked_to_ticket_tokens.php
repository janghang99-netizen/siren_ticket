<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** NFT 토큰: 체인을 다시 읽어 확인을 마친 상태(minted/burned/used)를 적어 둔다 — 지금 상태와 다르면 아직 확인 전 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_tokens', function (Blueprint $table) {
            $table->string('chain_checked', 12)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ticket_tokens', function (Blueprint $table) {
            $table->dropColumn('chain_checked');
        });
    }
};
