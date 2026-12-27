<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Niebieski proporzec (27.12.2026): klucz losowania meczu kolejki (mecz Lecha w tej kolejce). Zmiana w kalendarzu gry
 * (inny mecz Lecha w kolejce, nowa kolejka przed nią) zmienia klucz, więc mecz o proporzec losuje się od nowa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pennant_rounds', function (Blueprint $table) {
            $table->string('draw_key', 64)->nullable()->after('fixture_id');
        });
    }

    public function down(): void
    {
        Schema::table('pennant_rounds', function (Blueprint $table) {
            $table->dropColumn('draw_key');
        });
    }
};
