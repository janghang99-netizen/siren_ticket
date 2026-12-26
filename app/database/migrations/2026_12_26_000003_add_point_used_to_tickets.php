<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 티켓: 유상 포인트로 낸 금액과 취소 때 돌려준 포인트 (paid_amount = 카드 등으로 낸 나머지) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->unsignedInteger('point_used')->default(0);
            $table->unsignedInteger('point_refunded')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn(['point_used', 'point_refunded']);
        });
    }
};
