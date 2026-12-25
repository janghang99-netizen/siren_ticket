<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 포인트 묶음(lot) — 충전 한 건이 한 묶음. 유효기간·환급·유상/무상 구분을 묶음 단위로 끝까지 따라간다. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('point_lots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('point_accounts')->restrictOnDelete();
            $t->string('origin', 80)->unique();                  // 어디서 생겼나 (예: charge:PC2612250001) — 같은 충전이 두 묶음이 되지 않게
            $t->string('kind', 10)->default('paid');             // paid(유상) / bonus(충전 덤 — 지금은 쓰지 않는다)
            $t->unsignedBigInteger('granted');
            $t->unsignedBigInteger('remaining');
            $t->dateTime('expires_at')->nullable();
            $t->string('status', 10)->default('active');         // active / depleted / expired / refunded
            $t->timestamps();
            $t->index(['account_id', 'status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('point_lots');
    }
};
