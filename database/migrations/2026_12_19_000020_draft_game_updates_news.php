<?php

use App\Support\GameUpdates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Szkice artykułów „Nowości w grze” (19.12.2026): zmiany z sezonu w pięciu newsach z okładkami (App\Support\GameUpdates).
 * Bez daty publikacji, więc widzi je tylko panel newsów; publikuje je administrator po ostatniej kolejce.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Świeża baza (nowa instalacja, testy) nie ma sezonów, więc nie ma też o czym pisać.
        if (DB::table('seasons')->exists()) {
            GameUpdates::draft();
        }
    }

    public function down(): void
    {
        // Szkice zostają: mogły już zostać poprawione w panelu.
    }
};
