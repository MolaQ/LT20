<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kroki po rozliczeniu kolejki (22.12.2026, App\Support\RecalcSteps): co jeszcze zostało do policzenia, ile było prób,
 * ostatni błąd i wynik kontroli poprawności. null = kolejka rozliczona przed tą zmianą albo jeszcze nierozliczona.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matchdays', function (Blueprint $table) {
            $table->json('post_steps')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('matchdays', function (Blueprint $table) {
            $table->dropColumn('post_steps');
        });
    }
};
