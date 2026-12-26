<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 유상 포인트 환급 신청: 신청 즉시 원장에서 빼 두고(type refund), 운영사가 입금하면 완료, 거절·철회하면 되돌린다 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('point_refunds', function (Blueprint $table) {
            $table->id();
            $table->string('request_no', 24);
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('member_id');
            $table->unsignedInteger('amount');            // 뺀 포인트
            $table->unsignedInteger('fee');               // 환급 수수료
            $table->unsignedInteger('payout');            // 입금할 금액 = amount - fee
            $table->string('status', 12)->default('requested');   // requested · paid · rejected · withdrawn
            $table->text('breakdown')->nullable();        // 충전 건별 계산 (json)
            $table->string('bank_name', 40)->nullable();
            $table->text('bank_account')->nullable();     // 암호화해서 저장, 거절·철회하면 지운다
            $table->string('bank_holder', 40)->nullable();
            $table->unsignedBigInteger('entry_id');       // 원장의 refund 줄
            $table->unsignedBigInteger('processed_by')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->string('memo', 200)->nullable();
            $table->timestamps();
            $table->unique(['request_no']);
            $table->index(['account_id']);
            $table->index(['status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('point_refunds');
    }
};
