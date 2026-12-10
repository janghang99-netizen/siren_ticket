<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 정산 보고서 메일 발송 기록 (원본 다담다 settle_mail_log, 2bc3f38f 2026-12-03) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settle_mail_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $t->string('mail_to');
            $t->string('subject', 200);
            $t->date('period_from');
            $t->date('period_to');
            $t->boolean('ok')->default(false);
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settle_mail_logs');
    }
};
