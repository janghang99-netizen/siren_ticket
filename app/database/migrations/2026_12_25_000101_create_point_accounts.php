<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 유상 포인트(돈 주고 충전한 포인트) 계정 — 회원 한 명에 하나.
 * 무상 마일리지(customers.mileage_balance)와 섞지 않는다: 환급·회계·등록 면제 한도 계산이 유상분에만 걸린다.
 * 금액은 원 단위 정수, 1포인트 = 1원.
 * (포인트 테이블은 하나씩 따로 만든다 — MariaDB 는 DDL 이 롤백되지 않아, 중간에 실패해도 어디까지 됐는지 분명하게.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('point_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('member_id')->unique()->constrained()->restrictOnDelete();   // 잔액이 남은 회원을 지워 부채를 없애지 못하게
            $t->unsignedBigInteger('balance')->default(0);
            $t->unsignedBigInteger('last_seq')->default(0);      // 이 계정 원장의 마지막 순번
            $t->char('last_hash', 64)->nullable();               // 이 계정 원장의 마지막 행 해시
            $t->string('status', 10)->default('active');         // active / frozen(대사 불일치·분쟁) / closed
            $t->string('frozen_reason', 200)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('point_accounts');
    }
};
