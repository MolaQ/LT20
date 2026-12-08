<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chwile kliknięcia etapów meczu w protokole (App\Support\LiveScore::setPhase): etap => znacznik czasu.
 * Z nich liczymy minutę meczu i etap bez przesunięcia o doliczony czas (np. druga połowa rusza 15 minut po przerwie).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matchdays', function (Blueprint $table) {
            $table->json('live_phase_times')->nullable()->after('live_phase');
        });
    }

    public function down(): void
    {
        Schema::table('matchdays', function (Blueprint $table) {
            $table->dropColumn('live_phase_times');
        });
    }
};
