<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 슈퍼관리자 OTP(2단계 인증) — 원본 다담다 happy_admin_otp(2026-12-16) 이식.
 * 비밀키는 암호화해서 넣고, 마지막으로 쓴 시간칸(재사용 차단)·연속 실패 수·잠금 시각을 함께 둔다.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->text('otp_secret')->nullable();
            $t->timestamp('otp_confirmed_at')->nullable();
            $t->unsignedBigInteger('otp_last_step')->nullable();
            $t->unsignedSmallInteger('otp_fail_count')->default(0);
            $t->timestamp('otp_locked_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['otp_secret', 'otp_confirmed_at', 'otp_last_step', 'otp_fail_count', 'otp_locked_until']));
    }
};
