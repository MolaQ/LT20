<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('private_leagues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('season_id')->constrained()->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('invite_code', 12)->unique();
            $table->timestamps();

            $table->unique(['season_id', 'owner_id']);
        });

        Schema::create('private_league_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('private_league_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('joined_at');
            $table->timestamps();

            $table->unique(['private_league_id', 'user_id']);
            $table->index(['user_id', 'private_league_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('private_league_members');
        Schema::dropIfExists('private_leagues');
    }
};
