<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Bot;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\User;
use App\Support\AwardRace;
use App\Support\PageCache;
use Livewire\Livewire;

// Wyścig o nagrody (/nagrody): klasyfikacje na żywo, zmiana miejsca po ostatniej kolejce, moje miejsca i zakładka na profilu.

function raceScore(Matchday $matchday, SeasonTeam $team, string $set, array $values): void
{
    TeamScore::create(['matchday_id' => $matchday->id, 'season_team_id' => $team->id, 'user_id' => $team->user_id, 'bot_id' => $team->bot_id,
        'score_set' => $set] + $values);
}

function raceSeason(): array
{
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $first = Matchday::create(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Legia', 'is_home' => true, 'kickoff_at' => now()->subWeek(), 'status' => MatchdayStatus::Played->value]);
    $second = Matchday::create(['season_id' => $season->id, 'number' => 2, 'opponent' => 'Pogoń', 'is_home' => false, 'kickoff_at' => now()->subDays(3), 'status' => MatchdayStatus::Played->value]);
    Matchday::create(['season_id' => $season->id, 'number' => 3, 'opponent' => 'Raków', 'is_home' => true, 'kickoff_at' => now()->addDay(), 'status' => MatchdayStatus::Planned->value]);

    $ada = User::factory()->create(['team_name' => 'Ada FC']);
    $bob = User::factory()->create(['team_name' => 'Bob United']);
    $bot = Bot::create(['name' => 'Robo Lech', 'sort_order' => 1, 'is_active' => true]);

    $teams = [
        'ada' => SeasonTeam::create(['season_id' => $season->id, 'position' => 12, 'user_id' => $ada->id]), // I liga
        'bob' => SeasonTeam::create(['season_id' => $season->id, 'position' => 3, 'user_id' => $bob->id]), // Ekstraklasa
        'bot' => SeasonTeam::create(['season_id' => $season->id, 'position' => 5, 'bot_id' => $bot->id]),
    ];

    // Kolejka 1: Bob prowadzi. Kolejka 2: Ada wyprzedza Boba w MVP.
    raceScore($first, $teams['bob'], 'league', ['outcome_hit' => true, 'offense_bonus' => 3, 'defense_bonus' => 2, 'offense' => 5]);
    raceScore($first, $teams['ada'], 'league', ['outcome_hit' => true, 'offense_bonus' => 1, 'defense_bonus' => 1, 'offense' => 2]);
    raceScore($first, $teams['bot'], 'league', ['offense_bonus' => 1, 'offense' => 1]);
    raceScore($second, $teams['ada'], 'league', ['outcome_hit' => true, 'offense_bonus' => 4, 'defense_bonus' => 2, 'offense' => 6]);
    // Puchar liczy się do każdej nagrody (17.12.2026): Bob ma w nim 1 punkt ataku i 1 obrony.
    raceScore($second, $teams['bob'], 'cup', ['outcome_hit' => false, 'offense_bonus' => 1, 'defense_bonus' => 1, 'offense' => 8]);

    return [$season, $teams, $ada, $bob];
}

test('the race ranks every award live and shows the change after the last matchday', function () {
    [$season, $teams] = raceSeason();

    $mvp = AwardRace::ranking($season, 'mvp');
    expect(array_column($mvp, 'name'))->toBe(['Ada FC', 'Bob United', 'Robo Lech'])
        ->and($mvp[0]['value'])->toBe(10) // 2 rozstrzygnięcia + 5 ataku + 3 obrony
        ->and($mvp[0]['move'])->toBe(1)
        ->and($mvp[1]['value'])->toBe(8) // 6 z ligi + 2 z pucharu
        ->and($mvp[1]['move'])->toBe(-1);

    $ball = AwardRace::ranking($season, 'golden_ball');
    expect($ball[0]['name'])->toBe('Bob United')->and($ball[0]['value'])->toBe(13);

    $gloves = AwardRace::ranking($season, 'golden_gloves');
    expect($gloves[0]['value'])->toBe(3)->and($gloves[1]['value'])->toBe(3); // Bob 2 + 1 z pucharu, Ada 1 + 2

    // Remis bez punktów: wyższa liga, potem wyższa pozycja na liście.
    expect(AwardRace::data($season)['remaining'])->toBe(1)
        ->and(AwardRace::data($season)['last'])->toBe(2);
});

test('the awards page shows my places and opens on my row', function () {
    [, , $ada] = raceSeason();

    $this->actingAs($ada)->get(route('awards'))
        ->assertOk()
        ->assertSee(__('Race for the awards'))
        ->assertSee(__('Your places: :team', ['team' => 'Ada FC']))
        ->assertSee('Bob United');

    $this->get(route('awards', ['nagroda' => 'golden_gloves']))->assertOk()->assertSee('Robo Lech');
});

test('the team profile has an awards tab with the team place', function () {
    [, , $ada] = raceSeason();

    $this->get(route('team.show', ['user' => $ada, 'widok' => 'nagrody']))
        ->assertOk()
        ->assertSee(__('Full tables'))
        ->assertSee(__(':place. place', ['place' => 1]));
});

test('the awards page waits for the first settled matchday', function () {
    Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);

    $this->get(route('awards'))->assertOk()->assertSee(__('The race starts after the first settled matchday of the season.'));
});

test('the awards table shows 10, 20 or 50 rows per page', function () {
    [, , $ada] = raceSeason();

    Livewire::actingAs($ada)->test('pages::awards')
        ->assertSet('perPage', 20)
        ->set('perPage', 10)
        ->assertSet('perPage', 10)
        ->assertSee(__('Rows per page'))
        ->set('perPage', 7)
        ->assertSet('perPage', 20);
});

test('pitch hooligans rank teams by card points: a yellow 1, two yellows 3, a red 7', function () {
    expect(AwardRace::cardPoints(1, false))->toBe(1)
        ->and(AwardRace::cardPoints(2, false))->toBe(3)
        ->and(AwardRace::cardPoints(0, true))->toBe(7)
        ->and(AwardRace::cardPoints(1, true))->toBe(8);

    [$season, $teams] = raceSeason();
    $matchday = Matchday::where('season_id', $season->id)->where('number', 2)->first();
    raceScore($matchday, $teams['bot'], 'cup', ['yellow_cards' => 1, 'red_cards' => 1, 'card_points' => 8]);
    TeamScore::where('season_team_id', $teams['ada']->id)->where('matchday_id', $matchday->id)->update(['yellow_cards' => 2, 'card_points' => 3]);
    PageCache::flush();

    $rows = AwardRace::ranking($season, 'hooligans');
    expect($rows[0]['name'])->toBe('Robo Lech')
        ->and($rows[0]['value'])->toBe(8)
        ->and($rows[1]['name'])->toBe('Ada FC')
        ->and($rows[1]['value'])->toBe(3);
});

test('an award has a friendly address without a query string', function () {
    expect(route('awards', ['award_slug' => 'golden-boot']))->toEndWith('/nagrody/golden-boot');

    [, , $ada] = raceSeason();

    Livewire::actingAs($ada)->test('pages::awards', ['award_slug' => 'golden-boot'])
        ->assertSet('award', 'golden_boot');
    Livewire::actingAs($ada)->test('pages::awards', ['award_slug' => 'nie-ma-takiej'])
        ->assertSet('award', 'mvp');
});
