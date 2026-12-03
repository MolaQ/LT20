<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seria wpisów po kolejce (App\Support\SocialRecap, 03.12.2026): ustawienia serii (kolejność i wyłączone wpisy)
 * przy stronie na Facebooku oraz zaplanowane wpisy serii (kolejka, rodzaj wpisu, grafiki i link).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_accounts', function (Blueprint $table) {
            $table->json('recap')->nullable()->after('auto_results');
        });

        Schema::table('social_schedules', function (Blueprint $table) {
            $table->foreignId('matchday_id')->nullable()->after('competition_id')->constrained()->nullOnDelete();
            $table->string('recap', 30)->nullable()->after('matchday_id');
            $table->json('images')->nullable()->after('image_path');
            $table->string('link', 500)->nullable()->after('message');
        });
    }

    public function down(): void
    {
        Schema::table('social_schedules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('matchday_id');
            $table->dropColumn(['recap', 'images', 'link']);
        });

        Schema::table('social_accounts', function (Blueprint $table) {
            $table->dropColumn('recap');
        });
    }
};
