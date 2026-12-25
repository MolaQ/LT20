<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\Tip;
use App\Models\User;
use App\Support\PremiumStats;
use Livewire\Livewire;

// Twój sezon w liczbach (PremiumStats::wrap, 09.12.2026): punkty, najlepsza kolejka, ulubiony typ, miejsce w lidze
// i najwyższe zwycięstwo; karta na stronie statystyk także bez premium.

test('the season wrap sums the season of a player', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $league = Competition::create(['season_id' => $season->id, 'type' => 'league', 'tier' => 1, 'name' => 'Ekstraklasa']);
    $me = User::factory()->create(['team_name' => 'FC Podsumowanie']);
    $other = User::factory()->create(['team_name' => 'Rywale z Wronek']);
    $mine = SeasonTeam::create(['season_id' => $season->id, 'position' => 1, 'user_id' => $me->id]);
    $theirs = SeasonTeam::create(['season_id' => $season->id, 'position' => 2, 'user_id' => $other->id]);
    $myEntry = CompetitionEntry::create(['competition_id' => $league->id, 'season_team_id' => $mine->id, 'seed' => 1]);
    $theirEntry = CompetitionEntry::create(['competition_id' => $league->id, 'season_team_id' => $theirs->id, 'seed' => 2]);

    foreach ([1 => [2, 1, 3, 2], 2 => [2, 1, 1, 5]] as $number => [$lech, $opponent, $points, $bonus]) {
        $matchday = Matchday::create(['season_id' => $season->id, 'number' => $number, 'opponent' => 'Rywal '.$number, 'is_home' => true,
            'kickoff_at' => now()->subWeeks(3 - $number), 'status' => MatchdayStatus::Played->value, 'lech_goals' => 2, 'opponent_goals' => 1]);
        Tip::create(['matchday_id' => $matchday->id, 'user_id' => $me->id, 'lech_goals' => $lech, 'opponent_goals' => $opponent, 'saved_at' => now()->subWeeks(3 - $number)]);
        TeamScore::create(['matchday_id' => $matchday->id, 'season_team_id' => $mine->id, 'user_id' => $me->id, 'score_set' => 'league',
            'has_tip' => true, 'tip_points' => $points, 'outcome_hit' => true, 'exact_hit' => $points === 3, 'offense_bonus' => $bonus]);
    }
    Fixture::create(['competition_id' => $league->id, 'round' => 1, 'home_entry_id' => $myEntry->id, 'away_entry_id' => $theirEntry->id, 'home_goals' => 4, 'away_goals' => 1]);

    $wrap = PremiumStats::wrap($me, $season);

    expect($wrap['played'])->toBe(2)
        ->and($wrap['points'])->toBe(11)
        ->and($wrap['best'])->toBe(['number' => 2, 'points' => 6])
        ->and($wrap['exact'])->toBe(1)
        ->and($wrap['outcome'])->toBe(100)
        ->and($wrap['favourite'])->toBe([2, 1, 2])
        ->and($wrap['win'])->toBe(['rival' => 'Rywale z Wronek', 'score' => '4:1', 'competition' => 'Ekstraklasa'])
        ->and($wrap['league']['of'])->toBe(2);

    Livewire::actingAs($me)->test('pages::my-stats')
        ->assertSee(__('Your season in numbers'))
        ->assertSee('Rywale z Wronek');

    // Profil drużyny: Sezon w liczbach widzi każdy (tu inny gracz bez premium).
    Livewire::actingAs($other)->test('pages::team-profile', ['user' => $me])
        ->set('tab', 'przeglad')
        ->assertSee(__('Season in numbers'))
        ->assertSee('Rywale z Wronek');

    expect(PremiumStats::wrap(User::factory()->create(), $season))->toBeNull();

    // Premium: porównanie z rywalem z najbliższej kolejki ligowej.
    config(['premium.free' => true]);
    Matchday::create(['season_id' => $season->id, 'number' => 3, 'opponent' => 'Rywal 3', 'is_home' => true, 'kickoff_at' => now()->addDays(2), 'status' => MatchdayStatus::Planned->value]);
    Fixture::create(['competition_id' => $league->id, 'round' => 3, 'home_entry_id' => $theirEntry->id, 'away_entry_id' => $myEntry->id]);

    Livewire::actingAs($me)->test('pages::my-stats')
        ->assertSee(__('You vs your rival'))
        ->assertSee(__('Your seasons'))
        // Bieżący sezon jako kolumna „w trakcie” zamiast pustej karty (16.12.2026).
        ->assertSee(__('in progress'))
        ->assertDontSee(__('Your history appears here after your first finished season.'));
});

test('the season wrap shows the rarest exact tip and compares the points with other players', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $me = User::factory()->create();
    $other = User::factory()->create();
    $mine = SeasonTeam::create(['season_id' => $season->id, 'position' => 1, 'user_id' => $me->id]);
    $theirs = SeasonTeam::create(['season_id' => $season->id, 'position' => 2, 'user_id' => $other->id]);
    $matchday = Matchday::create(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Legia', 'is_home' => true,
        'kickoff_at' => now()->subWeek(), 'status' => MatchdayStatus::Played->value, 'lech_goals' => 3, 'opponent_goals' => 1]);
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => $me->id, 'lech_goals' => 3, 'opponent_goals' => 1, 'saved_at' => now()->subWeek()]);
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => $other->id, 'lech_goals' => 1, 'opponent_goals' => 1, 'saved_at' => now()->subWeek()]);
    TeamScore::create(['matchday_id' => $matchday->id, 'season_team_id' => $mine->id, 'user_id' => $me->id, 'score_set' => 'league',
        'has_tip' => true, 'tip_points' => 3, 'outcome_hit' => true, 'exact_hit' => true]);
    TeamScore::create(['matchday_id' => $matchday->id, 'season_team_id' => $theirs->id, 'user_id' => $other->id, 'score_set' => 'league',
        'has_tip' => true, 'tip_points' => 0]);

    $wrap = PremiumStats::wrap($me, $season);

    expect($wrap['best_tip'])->toBe(['score' => '3:1', 'fixture' => $matchday->fixture, 'number' => 1, 'percent' => 50])
        ->and($wrap['compare'])->toBe(['average' => 2, 'best' => 3, 'better_than' => 100, 'players' => 2])
        ->and($wrap['player'])->toBeNull();
});
