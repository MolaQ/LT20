<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sparing z botem (App\Support\FriendlyPairing, 11.12.2026): gracz z puli bez rywala na 3 godziny przed meczem gra
 * z najlepszym wolnym botem. Bot typuje i wystawia skład jak w każdych rozgrywkach.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('friendlies', function (Blueprint $table) {
            $table->foreignId('opponent_bot_id')->nullable()->after('opponent_id')->constrained('bots')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('friendlies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('opponent_bot_id');
        });
    }
};
