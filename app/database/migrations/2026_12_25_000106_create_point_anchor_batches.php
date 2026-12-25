<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 유상 포인트 원장 묶음 — 묶음마다 해시 하나를 체인에 적는다 (id = 체인의 묶음 번호) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('point_anchor_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('from_entry_id');
            $table->unsignedBigInteger('to_entry_id');
            $table->unsignedInteger('entry_count');
            $table->char('merkle_root', 64);              // 이 묶음에 든 원장 줄들의 머클 루트
            $table->char('seal_hash', 64);                // 앞 묶음과 이어 붙인 해시 — 체인에 올라가는 값
            $table->string('status', 12)->default('sealed');   // sealed(묶음, 아직 체인 전) / sent / confirmed / conflict
            $table->string('network', 40)->nullable();
            $table->string('contract', 42)->nullable();
            $table->string('tx_hash', 66)->nullable();
            $table->unsignedBigInteger('block_number')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 255)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('point_anchor_batches');
    }
};
