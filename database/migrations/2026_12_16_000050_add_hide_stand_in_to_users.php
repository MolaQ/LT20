<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Gracz może ukryć trofeum zastępcze („Zero tituli”) w swojej pustej gablocie (profil → Ustawienia, 16.12.2026). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'hide_stand_in')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('hide_stand_in')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'hide_stand_in')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('hide_stand_in');
            });
        }
    }
};
