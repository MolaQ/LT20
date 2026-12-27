<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Niebieski proporzec (27.12.2026, App\Support\Pennant, moduł Modules::PENNANT):
 *  - pennant_rounds: historia proporca po kolejkach sezonu (posiadacz, wylosowany mecz, wynik). Liczona od nowa
 *    przy każdym przeliczeniu kolejki (RecalcSteps), więc zawsze zgadza się z wynikami meczów.
 *  - pennant_settings: ustawienia z panelu (barwy fany).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pennant_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('season_id')->constrained()->cascadeOnDelete();
            $table->foreignId('matchday_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->unsignedBigInteger('holder_team_id');
            $table->unsignedBigInteger('holder_user_id');
            $table->unsignedBigInteger('fixture_id')->nullable();
            $table->unsignedBigInteger('challenger_team_id')->nullable();
            $table->unsignedBigInteger('challenger_user_id')->nullable();
            // pending (przed wynikiem), defended, captured, walkover, rest (kolejka bez obrony)
            $table->string('outcome', 12);
            $table->unsignedBigInteger('new_holder_team_id')->nullable();
            $table->unsignedBigInteger('new_holder_user_id')->nullable();
            $table->timestamp('played_at')->nullable();
            $table->timestamps();
            $table->unique(['season_id', 'number']);
        });

        Schema::create('pennant_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pennant_settings');
        Schema::dropIfExists('pennant_rounds');
    }
};
