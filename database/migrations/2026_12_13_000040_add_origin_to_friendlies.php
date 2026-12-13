<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skąd się wziął sparing (13.12.2026, panel sparingów): draw (losowanie), challenge (wskazanie rywala), rematch
 * (rewanż), link (link dla znajomego), pool (przydział z puli), admin (umówiony w panelu). Starsze sparingi: null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('friendlies', function (Blueprint $table) {
            $table->string('origin', 16)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('friendlies', function (Blueprint $table) {
            $table->dropColumn('origin');
        });
    }
};
