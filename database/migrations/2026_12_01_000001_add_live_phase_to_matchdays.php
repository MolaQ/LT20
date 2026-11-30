<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Etap meczu na żywo ustawiany przez admina w protokole (App\Support\LiveScore::PHASES), np. przerwa albo koniec meczu. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matchdays', function (Blueprint $table) {
            $table->string('live_phase', 20)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('matchdays', function (Blueprint $table) {
            $table->dropColumn('live_phase');
        });
    }
};
