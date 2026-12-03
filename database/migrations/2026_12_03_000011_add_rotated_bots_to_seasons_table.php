<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rotacja botów ustawiana przed sezonem (3.12.2026): ile najsłabszych botów z każdej ligi ostatniego poziomu
 * Ligi podwórkowej schodzi do kolejki oczekujących przy budowie listy tego sezonu (0 = bez rotacji).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seasons', function (Blueprint $table) {
            $table->unsignedTinyInteger('rotated_bots')->default(3)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('seasons', function (Blueprint $table) {
            $table->dropColumn('rotated_bots');
        });
    }
};
