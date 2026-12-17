<?php

use App\Models\GuideItem;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Każda nagroda indywidualna liczy się ze wszystkich rozgrywek (17.12.2026, wcześniej MVP i Złote Rękawice tylko z lig).
 * Podmienia treść zasady „Nagrody indywidualne” z panelu (guide_items) na nowy tekst z Support\Guide.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('guide_items')) {
            return;
        }

        $body = __('Season MVP: correct outcomes plus your players\' attack and defence points in all competitions. Golden Ball: the most goals in the whole season from all competitions (points for the tip plus your players\' attack points, without the rival\'s own goals). Golden Boot: the most attack points of your players (goals and assists) from all competitions. Golden Gloves: the most defensive bonus points (your players\' defence plus correct defence questions) in all competitions. On a tie the team with more trophies this season wins, then the higher league place. Top scorer of a league: the most goals in its table, on a tie the higher place. All awards give Hall of Fame points.', [], 'pl');

        GuideItem::where('kind', 'rules')->where('title', __('Individual awards', [], 'pl'))->update(['body' => $body]);
    }

    public function down(): void
    {
        // Treść zostaje: admin może ją zmienić w panelu.
    }
};
