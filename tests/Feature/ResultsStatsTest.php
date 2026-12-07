<?php

use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\User;
use App\Support\ResultsStats;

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
