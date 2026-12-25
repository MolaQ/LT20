<?php

use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\User;
use App\Support\ResultsStats;
use Livewire\Livewire;

// Statystyki pod tabelą i wynikami na /results (07.12.2026): najlepsza trójka pucharu z meczów i najwyższe zwycięstwa.

test('cup stats count wins and goals from the played fixtures and list the biggest wins', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $cup = Competition::create(['season_id' => $season->id, 'type' => 'cup', 'name' => 'Puchar Polski']);
    $entries = [];
    foreach (['Ada FC', 'Bob United', 'Cezary', 'Darek'] as $i => $name) {
        $team = SeasonTeam::create(['season_id' => $season->id, 'position' => $i + 1, 'user_id' => User::factory()->create(['team_name' => $name])->id]);
        $entries[] = CompetitionEntry::create(['competition_id' => $cup->id, 'season_team_id' => $team->id, 'seed' => $i + 1]);
    }
    Fixture::create(['competition_id' => $cup->id, 'round' => 1, 'home_entry_id' => $entries[0]->id, 'away_entry_id' => $entries[3]->id, 'home_goals' => 5, 'away_goals' => 0, 'winner_entry_id' => $entries[0]->id]);
    Fixture::create(['competition_id' => $cup->id, 'round' => 1, 'home_entry_id' => $entries[1]->id, 'away_entry_id' => $entries[2]->id, 'home_goals' => 1, 'away_goals' => 2, 'winner_entry_id' => $entries[2]->id]);

    $blocks = collect(ResultsStats::season($cup, collect(), 1, null))->keyBy('icon');

    expect(array_column($blocks['fire']['rows'], 'name'))->toBe(['Ada FC', 'Cezary', 'Bob United'])
        ->and($blocks['bolt']['rows'][0])->toMatchArray(['name' => 'Ada FC – Darek', 'value' => '5:0']);
});

test('a player sees the stats and his matches on the results page', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $league = Competition::create(['season_id' => $season->id, 'type' => 'league', 'tier' => 1, 'name' => 'Ekstraklasa']);
    $users = [];
    $entries = [];
    foreach (['Ada FC', 'Bob United'] as $i => $name) {
        $users[] = $user = User::factory()->create(['team_name' => $name]);
        $team = SeasonTeam::create(['season_id' => $season->id, 'position' => $i + 1, 'user_id' => $user->id]);
        $entries[] = CompetitionEntry::create(['competition_id' => $league->id, 'season_team_id' => $team->id, 'seed' => $i + 1]);
    }
    Fixture::create(['competition_id' => $league->id, 'round' => 1, 'home_entry_id' => $entries[0]->id, 'away_entry_id' => $entries[1]->id, 'home_goals' => 3, 'away_goals' => 1]);

    $page = Livewire::actingAs($users[0])->test('pages::results', ['season_slug' => 'sezon-1', 'competition_slug' => $league->slug(), 'round_slug' => 'kolejka-1']);

    $page->assertOk()->assertSee(__('Statistics'))->assertSee('3:1');
    expect(collect($page->instance()->seasonStats)->pluck('title'))->toContain(__('Most wins'), __('Biggest wins'));
});

test('the place column keeps room for the change arrow only when someone has moved', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $league = Competition::create(['season_id' => $season->id, 'type' => 'league', 'tier' => 1, 'name' => 'Ekstraklasa']);
    $entries = [];
    foreach (['Ada FC', 'Bob United'] as $i => $name) {
        $user = User::factory()->create(['team_name' => $name]);
        $team = SeasonTeam::create(['season_id' => $season->id, 'position' => $i + 1, 'user_id' => $user->id]);
        $entries[] = CompetitionEntry::create(['competition_id' => $league->id, 'season_team_id' => $team->id, 'seed' => $i + 1]);
    }
    Fixture::create(['competition_id' => $league->id, 'round' => 1, 'home_entry_id' => $entries[0]->id, 'away_entry_id' => $entries[1]->id, 'home_goals' => 1, 'away_goals' => 0]);
    Fixture::create(['competition_id' => $league->id, 'round' => 2, 'home_entry_id' => $entries[1]->id, 'away_entry_id' => $entries[0]->id, 'home_goals' => 4, 'away_goals' => 0]);

    $page = fn (int $round) => Livewire::test('pages::results', ['season_slug' => 'sezon-1', 'competition_slug' => $league->slug(), 'round_slug' => 'kolejka-' . $round]);

    $page(1)->assertOk()->assertSeeHtml('w-9 min-w-9 max-w-9')->assertDontSeeHtml('w-14 min-w-14 max-w-14');
    $page(2)->assertOk()->assertSeeHtml('w-14 min-w-14 max-w-14')->assertDontSeeHtml('w-9 min-w-9 max-w-9');
});
