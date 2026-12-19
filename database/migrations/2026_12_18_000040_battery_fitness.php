<?php

use App\Models\GuideItem;
use App\Support\Designation;
use App\Support\Guide;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kondycja jako bateria (18.12.2026, decyzja MolaQ: od razu, bez czekania na sezon 2): dłuższe ładowanie po meczu,
 * kreski i mnożniki z ustawień. Zapisane w panelu godziny odpoczynku przechodzą na nowe domyślne, znikają ustawienia
 * „prawie zregenerowanego”. Zasada „Regeneracja” w panelu zasad dostaje nowy tytuł i treść z Support\Guide.
 * Mecze już wpisane zachowują swoje godziny (MatchAppearance.rest_hours), więc nic nie przelicza się wstecz.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('designation_settings')) {
            DB::table('designation_settings')->where(fn ($q) => $q->where('key', 'like', 'rest_hours_%')->orWhereIn('key', ['tired_threshold_hours', 'tired_rest_factor']))->delete();
            Designation::forget();
        }

        if (! Schema::hasTable('guide_items')) {
            return;
        }

        [[$title, $body]] = Guide::recoveryRules('pl');
        $old = __('Recovery', [], 'pl');
        GuideItem::where('kind', 'rules')->whereIn('title', [is_string($old) ? $old : 'Recovery', $title])->update(['title' => $title, 'body' => $body]);
    }

    public function down(): void
    {
        // Ustawienia wracają do domyślnych z kodu, treść zasad zostaje do zmiany w panelu.
    }
};
