<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Statusy zawodników Lecha (19.12.2026, decyzja MolaQ): dostępny / niedostępny (powód, data powrotu) / odszedł z klubu.
 * Dawne „gra regularnie / zmiennik / rezerwowy” to teraz „dostępny”, dawny „niedostępny” zostaje niedostępnym.
 * Każde odejście to wpis w lech_player_departures: doświadczenie z tego pobytu w klubach graczy trafia do Hall of Fame
 * („Weterani”, Support\Departures), a po powrocie zawodnik zbiera je od zera.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lech_players', function (Blueprint $table) {
            // Powód niedostępności albo odejścia (np. „wypożyczony do Wisły”).
            $table->string('status_note', 120)->nullable()->after('status');
            // Niedostępny: dzień powrotu, od którego zawodnik sam wraca na „dostępny”.
            $table->date('returns_on')->nullable()->after('status_note');
        });

        DB::table('lech_players')->whereIn('status', ['regular', 'rotation', 'reserve'])->update(['status' => 'available']);
        DB::table('lech_players')->where('status', 'excluded')->update(['status' => 'unavailable']);

        Schema::table('lech_players', function (Blueprint $table) {
            $table->string('status', 20)->default('available')->change();
        });

        Schema::create('lech_player_departures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lech_player_id')->constrained()->cascadeOnDelete();
            // Sezon, do którego trafiają punkty Hall of Fame (bieżący w chwili odejścia).
            $table->foreignId('season_id')->nullable()->constrained()->nullOnDelete();
            // Koniec pobytu: liczy się doświadczenie z kolejek z gwizdkiem przed tą chwilą (od poprzedniego odejścia).
            $table->dateTime('departed_at')->index();
            $table->string('note', 120)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lech_player_departures');

        DB::table('lech_players')->where('status', 'available')->update(['status' => 'regular']);
        DB::table('lech_players')->whereIn('status', ['unavailable', 'departed'])->update(['status' => 'excluded']);

        Schema::table('lech_players', function (Blueprint $table) {
            $table->string('status', 20)->default('regular')->change();
            $table->dropColumn(['status_note', 'returns_on']);
        });
    }
};
