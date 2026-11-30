<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skuteczność podsumowania kolejki e-mailem (30.11.2026): ile maili poszło (matchdays.recap_sent) i kto kliknął
 * przycisk w mailu (recap_clicks, jeden wiersz na gracza i kolejkę).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matchdays', function (Blueprint $table) {
            $table->unsignedInteger('recap_sent')->nullable()->after('recap_email_at');
        });

        Schema::create('recap_clicks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('matchday_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('clicked_at');
            $table->unique(['matchday_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recap_clicks');
        Schema::table('matchdays', function (Blueprint $table) {
            $table->dropColumn('recap_sent');
        });
    }
};
