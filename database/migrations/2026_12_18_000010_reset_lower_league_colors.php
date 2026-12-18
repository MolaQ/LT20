<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nowa paleta lig od V ligi w dół (18.12.2026): usuwa barwy zapisane w panelu dla league_6 … league_11,
 * żeby od razu weszły nowe domyślne z CompetitionColors::DEFAULTS.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('competition_colors')) {
            return;
        }

        DB::table('competition_colors')
            ->whereIn('key', ['league_6', 'league_7', 'league_8', 'league_9', 'league_10', 'league_11'])
            ->delete();
    }

    public function down(): void
    {
        // Brak: poprzednie barwy wracają z panelu, jeśli ktoś je tam ustawi.
    }
};
