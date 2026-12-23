<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zmiana meczu w kolejce (23.12.2026, grafika „Zmiana w kolejce”): jaki mecz był w tej kolejce, zanim wskoczył obecny
 * (np. sparing przed planowanym meczem): rywal, u siebie/na wyjeździe, rozgrywki, termin, id kolejki i chwila zmiany.
 * Zapisuje Season::reorderMatchdays i Matchday::assignMatch. null = bez zmiany.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matchdays', function (Blueprint $table) {
            $table->json('replaced')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('matchdays', function (Blueprint $table) {
            $table->dropColumn('replaced');
        });
    }
};
