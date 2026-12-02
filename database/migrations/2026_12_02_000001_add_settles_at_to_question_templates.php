<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etap rozstrzygnięcia pytania z banku (2.12.2026): kiedy najwcześniej znamy odpowiedź (przed meczem, po 1. połowie,
 * w przerwie … koniec meczu, dogrywka, karne). W trakcie meczu panel pytań pokazuje do rozstrzygnięcia tylko pytania,
 * których etap już minął. Istniejące pytania dostają „koniec meczu”, admin przypisuje etapy ręcznie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('question_templates', function (Blueprint $table) {
            $table->string('settles_at', 20)->default('full_time')->after('category');
        });
    }

    public function down(): void
    {
        Schema::table('question_templates', function (Blueprint $table) {
            $table->dropColumn('settles_at');
        });
    }
};
