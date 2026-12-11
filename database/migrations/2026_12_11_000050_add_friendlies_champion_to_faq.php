<?php

use App\Models\GuideItem;
use App\Support\Guide;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Mistrz sparingów w FAQ edytowanym w panelu (guide_items, 11.12.2026): brakujące pytania o sparingi na końcu FAQ.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('guide_items') || ! GuideItem::where('kind', 'faq')->exists()) {
            return;
        }

        foreach (Guide::friendlyFaq('pl') as [$title, $body]) {
            if (! GuideItem::where('kind', 'faq')->where('title', $title)->exists()) {
                GuideItem::create(['kind' => 'faq', 'position' => (int) GuideItem::where('kind', 'faq')->max('position') + 1, 'title' => $title, 'body' => $body]);
            }
        }
    }

    public function down(): void
    {
        // Treść zostaje: admin może ją zmienić albo usunąć w panelu.
    }
};
