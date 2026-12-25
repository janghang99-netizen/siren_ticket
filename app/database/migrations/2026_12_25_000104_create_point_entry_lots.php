<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 원장 한 줄이 어느 묶음에서 얼마를 늘리고 줄였는지 — 취소하면 원래 묶음으로 되돌리는 근거. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('point_entry_lots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('entry_id')->constrained('point_entries')->restrictOnDelete();
            $t->foreignId('lot_id')->constrained('point_lots')->restrictOnDelete();
            $t->bigInteger('amount');                            // 원장과 같은 부호
            $t->unique(['entry_id', 'lot_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('point_entry_lots');
    }
};
