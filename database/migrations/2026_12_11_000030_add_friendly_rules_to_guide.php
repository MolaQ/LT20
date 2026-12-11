<?php

use App\Models\GuideItem;
use App\Support\Guide;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Sparingi w zasadach i FAQ edytowanych w panelu (guide_items, 11.12.2026): pozycja „Sparingi” przed „Nieaktywnością
 * i botami” (albo na końcu) i dwa pytania na końcu FAQ. Bez pozycji w tabeli strona i tak pokazuje
 * nowe teksty domyślne z Support\Guide.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('guide_items')) {
            return;
        }

        if (GuideItem::where('kind', 'rules')->exists()) {
            [[$title, $body]] = Guide::friendlyRules('pl');
            if (! GuideItem::where('kind', 'rules')->where('title', $title)->exists()) {
                $inactivity = __('Inactivity and bots', [], 'pl');
                $before = GuideItem::where('kind', 'rules')->where('title', is_string($inactivity) ? $inactivity : 'Inactivity and bots')->value('position');
                $position = $before ?? (int) GuideItem::where('kind', 'rules')->max('position') + 1;
                GuideItem::where('kind', 'rules')->where('position', '>=', $position)->increment('position');
                GuideItem::create(['kind' => 'rules', 'position' => $position, 'title' => $title, 'body' => $body]);
            }
        }

        if (GuideItem::where('kind', 'faq')->exists()) {
            foreach (Guide::friendlyFaq('pl') as [$title, $body]) {
                if (! GuideItem::where('kind', 'faq')->where('title', $title)->exists()) {
                    GuideItem::create(['kind' => 'faq', 'position' => (int) GuideItem::where('kind', 'faq')->max('position') + 1, 'title' => $title, 'body' => $body]);
                }
            }
        }
    }

    public function down(): void
    {
        // Treść zostaje: admin może ją zmienić albo usunąć w panelu.
    }
};
