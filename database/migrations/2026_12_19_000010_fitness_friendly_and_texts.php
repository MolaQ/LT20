<?php

use App\Models\GuideItem;
use App\Support\Designation;
use App\Support\Guide;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kondycja (19.12.2026, decyzja MolaQ): sparing ×0,5 i bez mnożnika za niepełną kondycję. Zapisany w panelu mnożnik
 * sparingów wraca do nowego domyślnego, a zasada „Kondycja” dostaje nowe opisy stanów (optymalna, dobra, średnia...).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('designation_settings')) {
            DB::table('designation_settings')->where('key', 'battery_friendly_factor')->delete();
            Designation::forget();
        }

        if (! Schema::hasTable('guide_items')) {
            return;
        }

        [[$title, $body]] = Guide::recoveryRules('pl');
        GuideItem::where('kind', 'rules')->where('title', $title)->update(['body' => $body]);
    }

    public function down(): void
    {
        // Ustawienia wracają do domyślnych z kodu, treść zasad zostaje do zmiany w panelu.
    }
};
