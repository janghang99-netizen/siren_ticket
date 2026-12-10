<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 대표자 생년월일(YYYYMMDD) — 국세청 신고자료(별지 제48호)에서 사업자등록번호가 없는 의뢰업체를 적을 때 쓴다 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', fn (Blueprint $t) => $t->string('representative_birth', 8)->nullable()->after('representative'));
    }

    public function down(): void
    {
        Schema::table('vendors', fn (Blueprint $t) => $t->dropColumn('representative_birth'));
    }
};
