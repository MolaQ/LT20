<?php

use App\Models\GuideItem;
use App\Support\Guide;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Pula sparingów dostaje rywali zaraz po rozliczeniu poprzedniej kolejki (16.12.2026, wcześniej 3 godziny przed meczem).
 * Podmienia treść zasad i FAQ o sparingach z panelu (guide_items) na nowe teksty z Support\Guide.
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
