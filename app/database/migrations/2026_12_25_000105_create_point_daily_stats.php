<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 하루 마감 집계 — 발행잔액·연 발행액(등록 면제 한도 감시)과 일일 대사 결과. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('point_daily_stats', function (Blueprint $t) {
            $t->id();
            $t->date('date')->unique();
            $t->unsignedBigInteger('charged')->default(0);
            $t->unsignedBigInteger('spent')->default(0);
            $t->unsignedBigInteger('restored')->default(0);
            $t->unsignedBigInteger('refunded')->default(0);
            $t->unsignedBigInteger('expired')->default(0);
            $t->unsignedBigInteger('outstanding')->default(0);    // 그날 마감 시점의 미사용 잔액 합계 (발행잔액)
            $t->unsignedBigInteger('issued_year')->default(0);    // 그해 1월 1일부터의 발행액 누계
            $t->unsignedBigInteger('issued_12m')->default(0);     // 최근 12개월 발행액
            $t->unsignedInteger('accounts')->default(0);
            $t->unsignedInteger('mismatches')->default(0);        // 대사에서 어긋난 계정 수
            $t->json('issues')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('point_daily_stats');
    }
};
