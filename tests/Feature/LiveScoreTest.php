<?php

use App\Enums\MatchdayStatus;
use App\Enums\Permission;
use App\Enums\RoleName;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\LechMatch;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\QuestionAnswer;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\Tip;
use App\Models\User;
use App\Support\LiveFeed;
use App\Support\LiveScore;
use App\Support\Standings;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role;

// Kolejka na żywo: wynik „gdyby teraz” z zakresem, tabele tylko w pamięci, odświeżenie po zmianie admina.

/** @return array{0: Matchday, 1: Competition, 2: User, 3: User, 4: Fixture} */
function liveSetup(int $lech = 2, int $opponent = 1): array
{
    Role::findOrCreate(RoleName::User->value, 'web');
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $matchday = Matchday::create([
        'season_id' => $season->id, 'number' => 1, 'opponent' => 'GKS Katowice', 'is_home' => true,
        'kickoff_at' => now()->subHour(), 'status' => MatchdayStatus::Planned->value,
    ]);
    $matchday->forceFill(['lech_goals' => $lech, 'opponent_goals' => $opponent])->save();
    $league = Competition::create(['season_id' => $season->id, 'type' => 'league', 'tier' => 1, 'name' => 'Ekstraklasa']);
    $entries = [];
    $users = [];
    foreach ([1, 2] as $position) {
        $user = User::factory()->create(['team_name' => 'Drużyna '.$position]);
        $user->assignRole(RoleName::User->value);
        $team = SeasonTeam::create(['season_id' => $season->id, 'position' => $position, 'user_id' => $user->id]);
        $entries[] = CompetitionEntry::create(['competition_id' => $league->id, 'season_team_id' => $team->id, 'seed' => $position]);
        $users[] = $user;
    }
    $fixture = Fixture::create(['competition_id' => $league->id, 'round' => 1, 'home_entry_id' => $entries[0]->id, 'away_entry_id' => $entries[1]->id]);

    return [$matchday, $league, $users[0], $users[1], $fixture];
}

test('a tip and open questions show the state now and the range', function () {
    $finals = LiveScore::finals(2, 1);
    $bonus = ['attack' => 0, 'defense' => 0, 'attack_missed' => false, 'defense_missed' => false, 'attack_open' => 3, 'defense_open' => 0];
    $side = LiveScore::side([2, 0], null, $bonus, $finals, 1, false);

    // Typ 2:0 przy wyniku 2:1: teraz 1 (rozstrzygnięcie), najwyżej 2 (np. 3:1), najmniej 0 (np. 2:2).
    expect([$side['tip']['now'], $side['tip']['min'], $side['tip']['max']])->toBe([1, 0, 2])
        ->and([$side['qa']['now'], $side['qa']['min'], $side['qa']['max'], $side['qa']['state']])->toBe([0, 0, 3, 'open'])
        ->and([$side['attack']['now'], $side['attack']['min'], $side['attack']['max']])->toBe([1, 0, 5]);
});

test('a miss wipes the side and a lost clean sheet is final', function () {
    $finals = LiveScore::finals(1, 1);
    $bonus = ['attack' => 0, 'defense' => 0, 'attack_missed' => false, 'defense_missed' => true, 'attack_open' => 0, 'defense_open' => 2];
    $side = LiveScore::side(null, ['attack' => 1, 'clean' => 0, 'own_goals' => 0, 'keepers' => 1, 'players' => []], $bonus, $finals, 1, false);

    expect($side['qd']['state'])->toBe('lost')
        ->and($side['clean']['state'])->toBe('lost')
        ->and([$side['players']['now'], $side['players']['state']])->toBe([1, 'sure']);
});

test('the live table counts the duel as if the match ended now without saving it', function () {
    [$matchday, $league, $home, $away, $fixture] = liveSetup(2, 1);
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => $home->id, 'lech_goals' => 2, 'opponent_goals' => 1, 'saved_at' => now()]);
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => $away->id, 'lech_goals' => 0, 'opponent_goals' => 2, 'saved_at' => now()]);

    expect(LiveScore::isLive($matchday->fresh()))->toBeTrue();
    $snapshot = LiveScore::snapshot($matchday->fresh());
    $row = $snapshot['fixtures'][$fixture->id];

    expect([$row['home']['now'], $row['away']['now']])->toBe([3, 0])
        ->and($row['decided'])->toBeFalse();

    $table = Standings::for($league, null, 1, LiveScore::tableFixtures($matchday->fresh(), $league));
    expect($table->first()['team']->user_id)->toBe($home->id)
        ->and($table->first()['points'])->toBe(3)
        ->and($fixture->fresh()->home_goals)->toBeNull();
});

test('settling a question in the match report refreshes the live pages', function () {
    [$matchday] = liveSetup();
    $matchday->update(['lech_match_id' => LechMatch::create(['opponent' => 'GKS Katowice', 'is_home' => true, 'kickoff_at' => $matchday->kickoff_at])->id]);
    $question = MatchdayQuestion::create(['matchday_id' => $matchday->id, 'score_set' => 'league', 'position' => 1, 'text' => 'Lech strzeli 2+ gole?']);
    PermissionModel::findOrCreate(Permission::SeasonEdit->value, 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo(Permission::SeasonEdit->value);
    $before = LiveScore::version($matchday);

    Livewire::actingAs($admin)->test('pages::dashboard.match-report', ['lechMatchId' => $matchday->lech_match_id, 'matchdayId' => $matchday->id])
        ->call('settleQuestion', $question->id, 'yes')
        ->call('setPhase', 'half_time');

    expect($question->fresh()->correct)->toBeTrue()
        ->and($matchday->fresh()->live_phase)->toBe('half_time')
        ->and(LiveScore::version($matchday))->toBeGreaterThan($before);
});

test('an answered open question widens the range of the duel', function () {
    [$matchday, , $home, , $fixture] = liveSetup(1, 0);
    $question = MatchdayQuestion::create(['matchday_id' => $matchday->id, 'score_set' => 'league', 'position' => 1, 'text' => 'Pytanie']);
    QuestionAnswer::create(['matchday_question_id' => $question->id, 'user_id' => $home->id, 'score_set' => 'league', 'answer' => true, 'side' => 'attack']);

    $before = LiveScore::snapshot($matchday->fresh())['fixtures'][$fixture->id]['home'];
    $question->update(['correct' => true]);
    LiveScore::touch($matchday);
    $after = LiveScore::snapshot($matchday->fresh())['fixtures'][$fixture->id]['home'];

    expect($before['max'])->toBeGreaterThan($before['now'])
        ->and($after['now'])->toBe($before['now'] + 1);
});

test('the results page shows the live banner during the match', function () {
    [$matchday, $league] = liveSetup();

    Livewire::test('pages::results', ['season_slug' => 'sezon-1', 'competition_slug' => $league->slug(), 'round_slug' => 'kolejka-1'])
        ->assertSee(__('LIVE'))
        ->assertSee('Drużyna 1');

    $matchday->update(['status' => MatchdayStatus::Played->value]);
    expect(LiveScore::isLive($matchday->fresh()))->toBeFalse();
});

test('without a stage from the admin the stage follows the clock', function () {
    [$matchday] = liveSetup();
    $matchday->update(['kickoff_at' => now()->subMinutes(70)]);

    expect(LiveScore::phase($matchday->fresh()))->toBe('second_half');

    $matchday->update(['kickoff_at' => now()->subMinutes(50)]);
    expect(LiveScore::phase($matchday->fresh()))->toBe('half_time');

    $matchday->update(['live_phase' => 'full_time']);
    expect(LiveScore::phase($matchday->fresh()))->toBe('full_time');
});

test('clicked stages keep the clock right despite added time', function () {
    [$matchday] = liveSetup();
    $matchday->update(['kickoff_at' => now()->subMinutes(52)]);

    // Przerwa kliknięta w 50. minucie zegara (5 minut doliczonych): przerwa trwa, choć sam zegar mówiłby inaczej.
    $this->travel(-2)->minutes();
    LiveScore::setPhase($matchday->fresh(), 'half_time');
    $this->travelBack();
    expect(LiveScore::phase($matchday->fresh()))->toBe('half_time')
        ->and(LiveScore::clock($matchday->fresh()))->toBeNull();

    // Bez kliknięcia „2. połowa” rusza sama 15 minut po przerwie i liczy od 46. minuty.
    $this->travel(13)->minutes();
    expect(LiveScore::phase($matchday->fresh()))->toBe('second_half')
        ->and(LiveScore::minuteLabel($matchday->fresh()))->toBe("46'");
    $this->travelBack();

    // Kliknięta „2. połowa”: minuta od kliknięcia, po 90. jako doliczony czas.
    LiveScore::setPhase($matchday->fresh(), 'second_half');
    $this->travel(47)->minutes();
    expect(LiveScore::phase($matchday->fresh()))->toBe('second_half')
        ->and(LiveScore::minuteLabel($matchday->fresh()))->toBe("90+3'");
    $this->travelBack();

    // Powrót do wcześniejszego etapu (pomyłka) usuwa czasy późniejszych, „Auto” czyści wszystko.
    LiveScore::setPhase($matchday->fresh(), 'half_time');
    expect(array_keys($matchday->fresh()->live_phase_times))->toBe(['half_time']);
    LiveScore::setPhase($matchday->fresh(), 'auto');
    expect($matchday->fresh()->live_phase)->toBeNull()
        ->and($matchday->fresh()->live_phase_times)->toBeNull();
});

test('the first half minute shows added time', function () {
    [$matchday] = liveSetup();
    $matchday->update(['kickoff_at' => now()->subMinutes(46)->subSeconds(30)]);

    expect(LiveScore::phase($matchday->fresh()))->toBe('first_half')
        ->and(LiveScore::minuteLabel($matchday->fresh()))->toBe("45+2'");
});

test('the live feed writes the state and competition files and records a goal of Lech', function () {
    [$matchday, $league] = liveSetup(1, 0);

    $state = LiveFeed::publish($matchday);
    expect($state['live'])->toBeTrue()
        ->and($state['competitions'])->toHaveCount(1)
        ->and($state['competitions'][0]['id'])->toBe($league->id)
        ->and($state['last_event'])->toBe(0);
    $file = json_decode((string) file_get_contents(public_path(ltrim($state['competitions'][0]['file'], '/'))), true);
    expect($file['fixtures'])->toHaveCount(1)
        ->and($file['table'])->toHaveCount(2);

    $matchday->forceFill(['lech_goals' => 2])->save();
    LiveScore::touch($matchday);
    $state = LiveFeed::publish($matchday->fresh());

    expect($state['last_event'])->toBeGreaterThan(0)
        ->and(json_decode((string) file_get_contents(public_path('live/state.json')), true)['v'])->toBe($state['v']);
    $this->get('/live/state.json')->assertOk();

    File::deleteDirectory(public_path('live'));
});

test('the live studio opens for guests and players', function () {
    [, , $home] = liveSetup();

    $this->get(route('live-studio'))->assertOk()->assertSee('liveStudio', false);
    $this->actingAs($home)->get(route('live-studio'))->assertOk();
});

test('the studio keeps the chosen competitions on the account', function () {
    [, $league, $home] = liveSetup();

    Livewire::actingAs($home)->test('pages::live-studio')->call('savePicks', [$league->id, (string) $league->id]);
    expect($home->fresh()->live_studio_picks)->toBe([$league->id]);

    Livewire::actingAs($home)->test('pages::live-studio')->call('savePicks', null);
    expect($home->fresh()->live_studio_picks)->toBeNull();
});

test('a matchday without live coverage is not live', function () {
    [$matchday] = liveSetup();
    $matchday->update(['lech_match_id' => LechMatch::create(['opponent' => 'GKS Katowice', 'is_home' => true, 'kickoff_at' => $matchday->kickoff_at])->id]);
    PermissionModel::findOrCreate(Permission::SeasonEdit->value, 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo(Permission::SeasonEdit->value);

    expect(LiveScore::isLive($matchday->fresh()))->toBeTrue();
    Livewire::actingAs($admin)->test('pages::dashboard.match-report', ['lechMatchId' => $matchday->lech_match_id, 'matchdayId' => $matchday->id])
        ->call('toggleLive');

    expect($matchday->fresh()->live_disabled)->toBeTrue()
        ->and(LiveScore::isLive($matchday->fresh()))->toBeFalse();
});
