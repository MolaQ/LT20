<?php

use App\Models\GuideItem;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Szanse na zwycięstwo to tylko procenty jako smaczek (04.12.2026): usuwa z zasad gry pozycję z rozpiską, jak są liczone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('guide_items')) {
            GuideItem::where('kind', 'rules')->whereIn('title', ['Szanse na zwycięstwo', 'Chances to win'])->delete();
        }
    }

    public function down(): void
    {
        // Rozpiska nie wraca.
    }
};
