<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Herby drużyn (App\Support\Crests, 09.12.2026): kiedy gracz sam zmienił swój herb w ustawieniach (panel Herby drużyn
 * oznacza takie herby). Zmiana przez administratora czyści znacznik.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('crest_by_user_at')->nullable()->after('crest_core');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('crest_by_user_at');
        });
    }
};
