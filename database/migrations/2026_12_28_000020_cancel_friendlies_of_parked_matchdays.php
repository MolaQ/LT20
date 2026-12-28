<?php

use App\Models\Matchday;
use App\Models\Season;
use App\Support\Friendlies;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Sparingi kolejek odłożonych do następnego sezonu (MolaQ, 28.12.2026): odwołane jak przy nowym odkładaniu
 * (Friendlies::releaseParked), razem z zawodnikami wybranymi poza rozgrywkami gracza. Odłożona kolejka zachowała
 * numer, a sezonem, z którego wyszła, jest bieżący sezon (nowy sezon przejmuje ją dopiero przy tworzeniu kolejek).
 * Bez powiadomień przy wgrywaniu paczki.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('friendlies')) {
            return;
        }

        $seasonId = Season::current()?->id;
        foreach (Matchday::whereNull('season_id')->get() as $matchday) {
            Friendlies::releaseParked($matchday, $seasonId, (int) $matchday->number, false);
        }
    }

    public function down(): void
    {
        // Odwołanych sparingów nie przywracamy.
    }
};
