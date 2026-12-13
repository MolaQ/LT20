<?php

use App\Models\Friendly;
use App\Models\Matchday;
use App\Support\Friendlies;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Sparingi bez pytań (13.12.2026): ponowne rozliczenie rozegranych sparingów tylko z typu i składu
 * (Friendlies::rescore). Zawodnicy, doświadczenie i odpoczynek zostają bez zmian.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('friendlies')) {
            return;
        }

        $ids = Friendly::whereNotNull('settled_at')->distinct()->pluck('matchday_id');
        foreach (Matchday::whereIn('id', $ids)->get() as $matchday) {
            Friendlies::rescore($matchday);
        }
    }

    public function down(): void
    {
        // Bez cofania: dawnych wyników z pytaniami nie przechowujemy.
    }
};
