<?php

use App\Models\GuideItem;
use App\Support\Guide;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Nowe zasady sparingów w zasadach i FAQ z panelu (guide_items, 13.12.2026): bez pytań, bez akceptacji, losowanie
 * i pewne miejsca w puli. Podmienia treść pozycji o tych samych tytułach; bez nich strona i tak pokazuje teksty
 * domyślne z Support\Guide.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('guide_items')) {
            return;
        }

        foreach (Guide::friendlyRules('pl') as [$title, $body]) {
            GuideItem::where('kind', 'rules')->where('title', $title)->update(['body' => $body]);
        }
        foreach (Guide::friendlyFaq('pl') as [$title, $body]) {
            GuideItem::where('kind', 'faq')->where('title', $title)->update(['body' => $body]);
        }
    }

    public function down(): void
    {
        // Treść zostaje: admin może ją zmienić w panelu.
    }
};
