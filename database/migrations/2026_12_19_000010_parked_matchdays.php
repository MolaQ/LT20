<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kolejka meczów (19.12.2026, decyzja MolaQ): mecz wypchnięty z pełnego sezonu (np. przez sparing) czeka z typami,
 * składami i odpowiedziami na następny sezon. Taka kolejka nie należy do żadnego sezonu (season_id = null), a przy
 * tworzeniu kolejek nowego sezonu staje się jego pierwszą kolejką (Season::adoptParkedMatchdays).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matchdays', function (Blueprint $table) {
            $table->foreignId('season_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Odłożone kolejki nie mają sezonu: bez tego nie da się przywrócić NOT NULL.
        DB::table('matchdays')->whereNull('season_id')->delete();

        Schema::table('matchdays', function (Blueprint $table) {
            $table->foreignId('season_id')->nullable(false)->change();
        });
    }
};
