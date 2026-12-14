<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\News;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\User;
use Livewire\Livewire;

// Nowy wygląd stron panelu (2.12.2026): terminarz, kwalifikacje do pucharów i newsy z banerem, liczbami i wyszukiwarką.

/** @return array{0: Season, 1: Competition, 2: list<CompetitionEntry>} */
function styleLeague(): array
{
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $league = Competition::create(['season_id' => $season->id, 'type' => 'league', 'tier' => 1, 'name' => 'Ekstraklasa']);
    $entries = [];
    foreach (['Kolejorz FC', 'Poznańskie Lwy', 'Bukowa Team'] as $i => $name) {
        $user = User::factory()->create(['team_name' => $name, 'name' => 'Gracz '.($i + 1)]); // stałe imię: losowe (np. „Elwyn”) pasowało do szukania „lwy”
        $team = SeasonTeam::create(['season_id' => $season->id, 'position' => $i + 1, 'user_id' => $user->id]);
        $entries[] = CompetitionEntry::create(['competition_id' => $league->id, 'season_team_id' => $team->id, 'seed' => $i + 1]);
    }

    return [$season, $league, $entries];
}

test('the fixtures page counts the season and the competition and finds a team', function () {
    [$season, $league, $entries] = styleLeague();
    Fixture::create(['competition_id' => $league->id, 'round' => 1, 'home_entry_id' => $entries[0]->id, 'away_entry_id' => $entries[1]->id, 'home_goals' => 4, 'away_goals' => 0]);
    Fixture::create(['competition_id' => $league->id, 'round' => 1, 'home_entry_id' => $entries[2]->id, 'away_entry_id' => $entries[0]->id, 'home_goals' => 3, 'away_goals' => 3]);
    Fixture::create(['competition_id' => $league->id, 'round' => 2, 'home_entry_id' => $entries[1]->id, 'away_entry_id' => $entries[2]->id]);
    Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Played->value]);
    Matchday::create(['season_id' => $season->id, 'number' => 2, 'status' => MatchdayStatus::Planned->value]);

    $page = Livewire::actingAs(User::factory()->create())->test('pages::dashboard.fixtures', ['seasonId' => $season->id]);

    expect($page->instance()->seasonStats)->toBe(['competitions' => 1, 'total' => 3, 'played' => 2, 'goals' => 10]);
    $stats = $page->instance()->competitionStats;
    expect([$stats['home'], $stats['draw'], $stats['away']])->toBe([1, 1, 0])
        ->and($stats['biggest']?->home_goals)->toBe(4)
        ->and($stats['wildest']?->home_goals)->toBe(3)
        ->and($page->instance()->table->first()['team']->name)->toBe('Kolejorz FC')
        ->and($page->instance()->nextRound)->toBe(2);

    $page->assertSee('Biggest win')->assertSee('Up next')
        ->set('team', 'lwy')
        ->assertSee('Matches of teams matching „lwy”');
    expect($page->instance()->teamFixtures)->toHaveCount(2);
});

test('the european qualification preview shows the cups as tabs with counts', function () {
    [$season] = styleLeague();

    Livewire::actingAs(User::factory()->create())->test('pages::dashboard.european-qualification', ['seasonId' => $season->id])
        ->assertSee('Places in the cups')
        ->assertSee('Human teams')
        ->assertSee('Kolejorz FC')
        ->assertSee('Find a team...');
});

test('the news page shows the rating share and the last publication', function () {
    $author = User::factory()->create();
    $news = News::create(['user_id' => $author->id, 'title' => 'Wielki mecz w niedzielę', 'body' => '<p>Raz dwa trzy</p>', 'published_at' => now()->subDay()]);
    News::create(['user_id' => $author->id, 'title' => 'Szkic zapowiedzi', 'body' => '<p>Tekst</p>']);
    $news->toggleVote(User::factory()->create()->id, 1);
    $news->toggleVote(User::factory()->create()->id, 1);
    $news->toggleVote(User::factory()->create()->id, -1);

    $page = Livewire::actingAs($author)->test('pages::dashboard.news');
    expect($page->instance()->stats['up'])->toBe(2)
        ->and($page->instance()->stats['down'])->toBe(1);
    $page->assertSee('67%')->assertSee('3 words')->assertSee('Open on the site');
});
