<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Herby drużyn (App\Support\Crests, 09.12.2026): herb jako JSON z elementami i jego „rdzeń” (kształt, podział i dwa kolory
 * pola), który nie może się powtórzyć. Boty mają wspólny herb, bez zapisu, więc dwa herby zawsze różnią się tym, co widać nawet w małym rozmiarze.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['users'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->json('crest')->nullable();
                $t->string('crest_core', 64)->nullable()->unique();
            });
        }
    }

    public function down(): void
    {
        foreach (['users'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->dropUnique($table.'_crest_core_unique');
                $t->dropColumn(['crest', 'crest_core']);
            });
        }
    }
};
