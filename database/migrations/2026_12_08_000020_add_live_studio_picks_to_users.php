<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rozgrywki wybrane w Studiu na żywo (id rozgrywek), wspólne dla wszystkich urządzeń gracza. Null = domyślne. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('live_studio_picks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('live_studio_picks');
        });
    }
};
