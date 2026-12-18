<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ustawienia asystenta gracza (18.12.2026, tryby automatu dla graczy): strategia składu, zasada dla zmęczonych,
 * odpowiedzi jak poprzednio i podział stron pytań. Null = domyślne (App\Support\PlayerAssist::prefs).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'assist_prefs')) {
            Schema::table('users', function (Blueprint $table) {
                $table->json('assist_prefs')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'assist_prefs')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('assist_prefs');
            });
        }
    }
};
