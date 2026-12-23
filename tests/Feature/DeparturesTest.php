<?php

use App\Enums\MatchdayStatus;
use App\Enums\PlayerStatus;
use App\Enums\SeasonStatus;
use App\Models\Conversation;
use App\Models\DesignatedPlayer;
use App\Models\HallOfFameAward;
use App\Models\LechPlayer;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\User;
use App\Support\Departures;
use App\Support\Squad;

// Odejście z Lecha (19.12.2026): doświadczenie z pobytu w klubie trafia do Hall of Fame („Weterani”), po powrocie
// zawodnik zbiera je od zera, a cofnięcie odejścia (pomyłka) zabiera punkty.

function departureSetup(): array
{
    Departures::forget();
    $user = User::factory()->create();
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $player = LechPlayer::create(['name' => 'Ishak', 'number' => 9, 'position' => 'forward']);

    foreach ([1 => 3.0, 2 => 2.5] as $number => $experience) {
        $matchday = Matchday::create(['season_id' => $season->id, 'number' => $number, 'opponent' => 'Legia', 'is_home' => true,
            'kickoff_at' => now()->subDays(10 - $number), 'status' => MatchdayStatus::Played->value]);
        DesignatedPlayer::create(['matchday_id' => $matchday->id, 'user_id' => $user->id, 'score_set' => 'league', 'lech_player_id' => $player->id,
            'counted' => true, 'matches' => 1, 'experience' => $experience]);
    }

    return [$user, $season, $player];
}

test('a departure moves the club experience to the Hall of Fame and resets it', function () {
    [$user, $season, $player] = departureSetup();

    expect(Squad::clubExperience($user->id, null)[$player->id])->toBe(5.5);

    Departures::depart($player, 'Sprzedany');

    $award = HallOfFameAward::where('kind', Departures::KIND)->sole();
    expect($award->user_id)->toBe($user->id)
        ->and($award->season_id)->toBe($season->id)
        ->and($award->points)->toBe(5.5)
        ->and($player->fresh()->status)->toBe(PlayerStatus::Departed)
        ->and(Squad::clubExperience($user->id, null)[$player->id] ?? 0.0)->toBe(0.0);
});

test('a player who comes back collects experience from zero and the next departure adds a new portion', function () {
    [$user, $season, $player] = departureSetup();

    Departures::depart($player, null, now()->subDays(5));
    $player->update(['status' => PlayerStatus::Available]);

    $matchday = Matchday::create(['season_id' => $season->id, 'number' => 3, 'opponent' => 'Raków', 'is_home' => true,
        'kickoff_at' => now()->subDays(2), 'status' => MatchdayStatus::Played->value]);
    DesignatedPlayer::create(['matchday_id' => $matchday->id, 'user_id' => $user->id, 'score_set' => 'league', 'lech_player_id' => $player->id,
        'counted' => true, 'matches' => 1, 'experience' => 4.0]);

    expect(Squad::clubExperience($user->id, null)[$player->id])->toBe(4.0);

    Departures::depart($player);

    expect(HallOfFameAward::where('kind', Departures::KIND)->orderBy('points')->pluck('points')->all())->toBe([4.0, 5.5]);
});

test('undoing a departure removes its Veterans points and the player is available again', function () {
    [$user, , $player] = departureSetup();

    Departures::depart($player);
    expect(Departures::undo($player))->toBe(0);

    expect(HallOfFameAward::where('kind', Departures::KIND)->count())->toBe(0)
        ->and($player->fresh()->status)->toBe(PlayerStatus::Available)
        ->and(Squad::clubExperience($user->id, null)[$player->id])->toBe(5.5);
});

test('an unavailable player is back on his return date', function () {
    $player = LechPlayer::create(['name' => 'Gumny', 'number' => 20, 'position' => 'defender', 'status' => 'unavailable',
        'status_note' => 'Wypożyczony', 'returns_on' => now()->subDay()->toDateString()]);

    expect(Departures::returnDue())->toBe(1)
        ->and($player->fresh()->status)->toBe(PlayerStatus::Available)
        ->and($player->fresh()->status_note)->toBeNull();
});

test('undoing a departure sends the explanation to every player who lost points', function () {
    [$user, , $player] = departureSetup();
    $admin = User::factory()->create();

    Departures::depart($player);

    expect(Departures::undo($player, $admin, 'Transfer nie doszedł do skutku.'))->toBe(1)
        ->and(Conversation::where('user_id', $user->id)->count())->toBe(1);
});
