<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publikowanie na profilach społecznościowych gry (App\Support\Facebook, 02.12.2026). Na początek strona na Facebooku:
 * podłączone konto z tokenem strony i ustawieniami automatycznych wpisów oraz dziennik opublikowanych wpisów
 * (automatyczny wpis „typowanie otwarte” i „po kolejce” idzie raz na kolejkę).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->unique();
            $table->string('account_id');
            $table->string('name');
            $table->text('token');
            $table->boolean('auto_open')->default(true);
            $table->boolean('auto_results')->default(true);
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('social_posts', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20);
            $table->string('kind', 20);
            $table->foreignId('matchday_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('message');
            $table->string('status', 20);
            $table->string('external_id')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();

            $table->index(['provider', 'kind', 'matchday_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_posts');
        Schema::dropIfExists('social_accounts');
    }
};
