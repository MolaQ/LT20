<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wiadomości gracz ↔ gracz (02.12.2026, App\Support\DirectMessages): jedna rozmowa na parę graczy, blokady
 * (zablokowany nie napisze) i zgłoszenia wiadomości do administratora.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('direct_threads', function (Blueprint $table) {
            $table->id();
            // Para graczy zawsze w kolejności: user_a_id < user_b_id (jedna rozmowa na parę).
            $table->foreignId('user_a_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('user_b_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('last_message_at')->nullable()->index();
            // Ostatnia przeczytana wiadomość każdej strony (id, jak w conversations).
            $table->unsignedBigInteger('a_read_id')->nullable();
            $table->unsignedBigInteger('b_read_id')->nullable();
            $table->timestamps();
            $table->unique(['user_a_id', 'user_b_id']);
            $table->index('user_b_id');
        });

        Schema::create('direct_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('direct_thread_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            // Usunięta przez admina po zgłoszeniu (treść znika, zostaje ślad).
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
            $table->index(['author_id', 'created_at']);
        });

        Schema::create('user_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('blocked_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'blocked_id']);
        });

        Schema::create('message_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('direct_message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 300)->nullable();
            // Rozpatrzone przez admina: dismissed (bez zmian) albo removed (wiadomość usunięta).
            $table->string('outcome', 20)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['direct_message_id', 'reporter_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_reports');
        Schema::dropIfExists('user_blocks');
        Schema::dropIfExists('direct_messages');
        Schema::dropIfExists('direct_threads');
    }
};
