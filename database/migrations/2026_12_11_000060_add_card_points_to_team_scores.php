<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Punkty za kartki wystawionych zawodników w kolejce (App\Support\AwardRace::cardPoints, 11.12.2026): żółta 1,
 * dwie żółte 3, czerwona 7. Do Boiskowych chuliganów i Fair Play. Dawne kolejki: żółte po 1 i czerwone po 7
 * (bez rozróżnienia drugiej żółtej, której wtedy nie zapisywaliśmy osobno).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_scores', function (Blueprint $table) {
            $table->unsignedSmallInteger('card_points')->default(0)->after('red_cards');
        });

        DB::table('team_scores')->where(fn ($q) => $q->where('yellow_cards', '>', 0)->orWhere('red_cards', '>', 0))
            ->update(['card_points' => DB::raw('yellow_cards + red_cards * 7')]);
    }

    public function down(): void
    {
        Schema::table('team_scores', function (Blueprint $table) {
            $table->dropColumn('card_points');
        });
    }
};
