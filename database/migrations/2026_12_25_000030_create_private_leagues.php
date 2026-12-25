<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prywatne ligi znajomych (25.12.2026, App\Support\PrivateLeagues, moduł Modules::PRIVATE_LEAGUES):
 *  - private_leagues: nazwa, założyciel i kod zaproszenia (link /ligi/zaproszenie/{kod}),
 *  - private_league_members: kto należy do ligi i od kiedy. Tabela ligi liczy się z punktów gry (team_scores).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('private_leagues', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('code', 12)->unique();
            $table->timestamps();
        });

        Schema::create('private_league_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('private_league_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('joined_at')->nullable();
            $table->unique(['private_league_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('private_league_members');
        Schema::dropIfExists('private_leagues');
    }
};
