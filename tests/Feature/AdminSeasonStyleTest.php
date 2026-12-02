<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Bot;
use App\Models\Competition;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

// Nowy wygląd grupy „Sezon” w panelu (2.12.2026): sezony, lista zespołów, rozgrywki, Hall of Fame i lista na nowy sezon.

test('seasons are cards with team, competition and matchday counts', function () {
    $season = Season::create(['number' => 3, 'status' => SeasonStatus::Active->value, 'slogan' => 'Z popiołów']);
    SeasonTeam::create(['season_id' => $season->id, 'position' => 1, 'user_id' => User::factory()->create()->id]);
    Competition::create(['season_id' => $season->id, 'type' => 'league', 'tier' => 1, 'name' => 'Ekstraklasa']);
    Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Played->value]);

    $page = Livewire::actingAs(User::factory()->create())->test('pages::dashboard.seasons');
    $row = $page->instance()->seasons->first();

    expect([$row->teams_count, $row->competitions_count, $row->played_count])->toBe([1, 1, 1]);
    $page->assertSee('Z popiołów')->assertSee('Played matchdays')->assertSee('No sponsor');
});

test('the team list search finds a team in any league and shows the league', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    SeasonTeam::create(['season_id' => $season->id, 'position' => 1, 'user_id' => User::factory()->create(['team_name' => 'Kolejorz FC'])->id]);
    SeasonTeam::create(['season_id' => $season->id, 'position' => 15, 'user_id' => User::factory()->create(['team_name' => 'Bukowa Team'])->id]);
    SeasonTeam::create(['season_id' => $season->id, 'position' => 16, 'bot_id' => Bot::create(['name' => 'Robo Bukowa', 'sort_order' => 1, 'is_active' => true])->id]);

    $page = Livewire::actingAs(User::factory()->create())->test('pages::dashboard.season-teams', ['seasonId' => $season->id]);
    expect($page->instance()->teams->pluck('name')->all())->toBe(['Kolejorz FC']);

    $page->set('search', 'bukowa');
    expect($page->instance()->searching)->toBeTrue()
        ->and($page->instance()->teams->pluck('name')->all())->toBe(['Bukowa Team', 'Robo Bukowa']);
    $page->assertSee('Players without a league');

    // Wybór ligi czyści wyszukiwarkę.
    $page->set('leagueTier', 2)->assertSet('search', '');
});

test('the hall of fame banner counts trophies and names the leader', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Finished->value]);
    $user = User::factory()->create(['team_name' => 'Kolejorz FC']);
    DB::table('hall_of_fame_awards')->insert([
        ['season_id' => $season->id, 'user_id' => $user->id, 'kind' => 'title', 'trophy' => 'league_1', 'points' => 50, 'created_at' => now(), 'updated_at' => now()],
        ['season_id' => $season->id, 'user_id' => $user->id, 'kind' => 'won', 'trophy' => null, 'points' => 3, 'created_at' => now(), 'updated_at' => now()],
    ]);

    $page = Livewire::actingAs(User::factory()->create())->test('pages::dashboard.hall-of-fame');
    expect($page->instance()->summary)->toMatchArray(['trophies' => 1, 'points' => 53.0, 'leader' => 'Kolejorz FC']);
    $page->assertSee('Trophies awarded')->assertSee('Find a trophy...');
});

test('the competitions page shows the banner for a season without manual competitions', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Draft->value]);

    Livewire::actingAs(User::factory()->create())->test('pages::dashboard.competitions', ['seasonId' => $season->id])
        ->assertSee('Competitions created by hand')
        ->assertSee('No competitions created by hand yet.');
});
