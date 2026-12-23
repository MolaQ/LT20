<?php

use App\Support\GameUpdates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Schema;

/**
 * Kondycja (23.12.2026, MolaQ): zawodnicy się regenerują, a nie ładują. Artykuł „Kondycja zawodników: baterie”
 * z „Nowości w grze” dostaje poprawione zdania i okładkę z nowym podtytułem (App\Support\GameUpdates::fixBatteryWording).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('news')) {
            return;
        }

        $previous = App::getLocale();
        App::setLocale((string) (array_key_first(config('club.locales', [])) ?: 'pl'));
        try {
            GameUpdates::fixBatteryWording();
        } finally {
            App::setLocale($previous);
        }
    }

    public function down(): void
    {
        // Poprawione zdania zostają.
    }
};
