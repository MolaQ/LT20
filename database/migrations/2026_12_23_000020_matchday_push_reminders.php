<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skuteczność przypomnień o typach (23.12.2026, 2.4.121): kto dostał push „dzień przed” (eve) i „ostatni dzwonek”
 * (reminder) w której kolejce. Statystyki powiadomień porównują to z chwilą pierwszego typu gracza (tips.created_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('matchday_push_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('matchday_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->timestamp('sent_at');
            $table->unique(['matchday_id', 'user_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matchday_push_reminders');
    }
};
