<?php

use App\Actions\Results\SaveMatchdayResult;
use App\Actions\Seasons\AwardHallOfFame;
use App\Enums\MatchdayStatus;
use App\Enums\Permission;
use App\Enums\RoleName;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\HallOfFameAward;
use App\Models\LechMatch;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\Tip;
use App\Models\User;
use App\Models\UserBadge;
use App\Support\AdminAlerts;
use App\Support\Badges;
use App\Support\MatchdayCheck;
use App\Support\RecalcProgress;
use App\Support\RecalcSteps;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role;

// Przeliczenie kolejki: zapis hurtem, kroki po rozliczeniu, wznowienie po błędzie i kontrola poprawności.

/** @return array{0: Matchday, 1: Fixture, 2: Fixture, 3: Fixture, 4: list<User>} mecz ligowy, dwa mecze pucharu i mecz następnej rundy */
function recalcSetup(): array
{
    Role::findOrCreate(RoleName::User->value, 'web');
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $matchday = Matchday::create(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Legia', 'is_home' => true,
        'kickoff_at' => now()->subHours(3), 'status' => MatchdayStatus::Planned->value]);
    $league = Competition::create(['season_id' => $season->id, 'type' => 'league', 'tier' => 1, 'name' => 'Ekstraklasa']);
    $cup = Competition::create(['season_id' => $season->id, 'type' => 'cup', 'name' => 'Puchar']);

    $users = [];
    $leagueEntries = [];
    $cupEntries = [];
    // Typy przy wyniku 2:1: 3 punkty, 0 punktów, 1 punkt, bez typu.
    foreach ([[2, 1], [0, 2], [3, 0], null] as $i => $tip) {
        $user = User::factory()->create(['team_name' => 'Drużyna '.($i + 1)]);
        $team = SeasonTeam::create(['season_id' => $season->id, 'position' => $i + 1, 'user_id' => $user->id]);
        $leagueEntries[] = CompetitionEntry::create(['competition_id' => $league->id, 'season_team_id' => $team->id, 'seed' => $i + 1]);
        $cupEntries[] = CompetitionEntry::create(['competition_id' => $cup->id, 'season_team_id' => $team->id, 'seed' => $i + 1]);
        if ($tip) {
            Tip::create(['matchday_id' => $matchday->id, 'user_id' => $user->id, 'lech_goals' => $tip[0], 'opponent_goals' => $tip[1],
                'saved_at' => now()->subDay(), 'save_order' => $i + 1]);
        }
        $users[] = $user;
    }

    $duel = Fixture::create(['competition_id' => $league->id, 'round' => 1, 'home_entry_id' => $leagueEntries[0]->id, 'away_entry_id' => $leagueEntries[1]->id]);
    $first = Fixture::create(['competition_id' => $cup->id, 'round' => 1, 'home_seat' => 1, 'away_seat' => 4,
        'home_entry_id' => $cupEntries[1]->id, 'away_entry_id' => $cupEntries[0]->id]);
    Fixture::create(['competition_id' => $cup->id, 'round' => 1, 'home_seat' => 2, 'away_seat' => 3,
        'home_entry_id' => $cupEntries[2]->id, 'away_entry_id' => $cupEntries[3]->id]);
    $next = Fixture::create(['competition_id' => $cup->id, 'round' => 2, 'home_seat' => 1, 'away_seat' => 2]);

    return [$matchday, $duel, $first, $next, $users];
}

/** Kroki przerwane dawno temu (harmonogram bierze dopiero takie). */
function recalcAge(Matchday $matchday): void
{
    $state = RecalcSteps::state($matchday->id);
    DB::table('matchdays')->where('id', $matchday->id)->update(['post_steps' => json_encode(['at' => time() - 600] + $state)]);
}

test('a recalculation settles the matches, moves cup winners on and finishes every step', function () {
    [$matchday, $duel, $first, $next] = recalcSetup();

    $stats = app(SaveMatchdayResult::class)->handle($matchday, 2, 1);

    $first->refresh();
    $next->refresh();
    expect($stats['fixtures'])->toBe(3)
        ->and([$duel->refresh()->home_goals, $duel->away_goals])->toBe([3, 0])
        ->and($first->winner_entry_id)->toBe($first->away_entry_id)
        ->and($next->home_entry_id)->toBe($first->away_entry_id)
        ->and($next->away_entry_id)->not->toBeNull()
        ->and(CompetitionEntry::find($first->home_entry_id)->eliminated_round)->toBe(1)
        ->and(RecalcSteps::state($matchday->id))->toMatchArray(['pending' => [], 'issues' => [], 'error' => '', 'attempts' => 1])
        ->and(HallOfFameAward::count())->toBeGreaterThan(0)
        ->and(UserBadge::where('badge', 'early_bird')->count())->toBe(1);
});

test('a corrected result moves the other team to the next cup round', function () {
    [$matchday, , $first, $next] = recalcSetup();
    app(SaveMatchdayResult::class)->handle($matchday, 2, 1);

    app(SaveMatchdayResult::class)->handle($matchday->refresh(), 0, 2);

    $first->refresh();
    expect($first->winner_entry_id)->toBe($first->home_entry_id)
        ->and($next->refresh()->home_entry_id)->toBe($first->home_entry_id)
        ->and(CompetitionEntry::find($first->home_entry_id)->eliminated_round)->toBeNull()
        ->and(CompetitionEntry::find($first->away_entry_id)->eliminated_round)->toBe(1)
        ->and(MatchdayCheck::issues($matchday->refresh()))->toBe([]);
});

test('a failed step keeps the points and is finished later', function () {
    [$matchday, $duel] = recalcSetup();
    app()->bind(AwardHallOfFame::class, fn () => throw new RuntimeException('no connection'));

    app(SaveMatchdayResult::class)->handle($matchday, 2, 1);

    // Punkty są, odznaki czekają na Hall of Fame (trofea), reszta policzona.
    $state = RecalcSteps::state($matchday->id);
    expect($matchday->refresh()->status)->toBe(MatchdayStatus::Played)
        ->and($duel->refresh()->home_goals)->toBe(3)
        ->and($state['pending'])->toBe(['hall_of_fame', 'badges'])
        ->and($state['error'])->toContain('no connection');

    // Świeże kroki mogą jeszcze czekać na workera, dopiero przerwane się dokańcza i zgłasza adminowi.
    expect(RecalcSteps::resumeStale())->toBe(0);
    recalcAge($matchday);
    expect(collect(AdminAlerts::all())->pluck('action.method'))->toContain('resumeRecalculation');

    app()->offsetUnset(AwardHallOfFame::class);
    $this->artisan('matchday:resume')->assertSuccessful();

    expect(RecalcSteps::state($matchday->id)['pending'])->toBe([])
        ->and(HallOfFameAward::count())->toBeGreaterThan(0)
        ->and(collect(AdminAlerts::all())->pluck('action.method'))->not->toContain('resumeRecalculation');
});

test('automatic attempts stop after the limit and the admin button starts again', function () {
    [$matchday] = recalcSetup();
    app(SaveMatchdayResult::class)->handle($matchday, 2, 1);
    DB::table('matchdays')->where('id', $matchday->id)->update(['post_steps' => json_encode(
        ['pending' => ['stats'], 'attempts' => RecalcSteps::MAX_ATTEMPTS, 'error' => '', 'issues' => [], 'at' => time() - 600])]);

    expect(RecalcSteps::resumeStale())->toBe(0)
        ->and(RecalcSteps::retry($matchday->id))->toBeTrue()
        ->and(RecalcSteps::state($matchday->id))->toMatchArray(['pending' => [], 'attempts' => 1]);
});

test('the check finds a changed result, a wrong promotion and changed points', function () {
    [$matchday, $duel, , $next] = recalcSetup();
    app(SaveMatchdayResult::class)->handle($matchday, 2, 1);
    $matchday->refresh();
    expect(MatchdayCheck::issues($matchday))->toBe([]);

    $duel->refresh()->update(['home_goals' => 1]);
    $next->refresh()->update(['home_entry_id' => null]);
    DB::table('team_scores')->where('matchday_id', $matchday->id)->where('score_set', 'league')->where('tip_points', 1)->update(['tip_points' => 2]);

    expect(MatchdayCheck::issues($matchday))->toBe(['score' => 1, 'advance' => 1, 'tips' => 1]);
});

test('the queued recalculation ends with every step done', function () {
    [$matchday] = recalcSetup();
    app(SaveMatchdayResult::class)->saveScore($matchday, 2, 1);

    RecalcProgress::start($matchday->id);

    expect(RecalcProgress::get($matchday->id)['status'])->toBe('done')
        ->and(RecalcSteps::state($matchday->id)['pending'])->toBe([]);
    RecalcProgress::forget($matchday->id);
});

test('badges of a finished season come from the archive and skip deleted accounts', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Finished->value]);
    $ada = User::factory()->create();
    $bob = User::factory()->create();
    foreach ([1, 2] as $number) {
        $matchday = Matchday::create(['season_id' => $season->id, 'number' => $number, 'opponent' => 'Legia', 'is_home' => true,
            'kickoff_at' => now()->subDays(10 - $number), 'status' => MatchdayStatus::Played->value, 'lech_goals' => 1, 'opponent_goals' => 0]);
        foreach ([$ada, $bob] as $i => $user) {
            Tip::create(['matchday_id' => $matchday->id, 'user_id' => $user->id, 'lech_goals' => 1, 'opponent_goals' => 0, 'saved_at' => now(), 'save_order' => $number * 10 + $i]);
        }
    }
    Badges::rebuild();
    expect(DB::table('season_archives')->where('key', 'badges-tips')->count())->toBe(1);

    $bob->delete();
    UserBadge::query()->delete();
    Badges::rebuild();

    expect(Badges::forUser($ada->id)['streak']['progress'])->toBe(2)
        ->and(Badges::forUser($ada->id)['iron_fan']['progress'])->toBe(1)
        ->and(UserBadge::where('user_id', $bob->id)->count())->toBe(0);
});

test('the progress shows every stage and goes on after the points are settled', function () {
    [$matchday] = recalcSetup();
    app(SaveMatchdayResult::class)->saveScore($matchday, 2, 1);
    $states = fn () => array_column(RecalcProgress::snapshot($matchday->id)['stages'], 'state', 'key');

    RecalcProgress::set($matchday->id, 2, 'Queue', 'queued');
    expect(array_unique(array_values($states())))->toBe(['todo'])
        ->and(RecalcProgress::active($matchday->id))->toBeTrue();

    RecalcProgress::stage($matchday->id, 'matches');
    expect($states())->toMatchArray(['points' => 'done', 'matches' => 'current', 'draws' => 'todo', 'check' => 'todo']);

    app(SaveMatchdayResult::class)->recalculate($matchday->refresh(), fn (string $stage) => RecalcProgress::stage($matchday->id, $stage), false);
    RecalcProgress::settled($matchday->id, 'Settled.');
    RecalcProgress::stage($matchday->id, 'hall_of_fame');
    expect($states())->toMatchArray(['points' => 'done', 'draws' => 'done', 'hall_of_fame' => 'current', 'stars' => 'todo'])
        ->and(RecalcProgress::active($matchday->id))->toBeTrue();

    RecalcSteps::resume($matchday->id);
    RecalcProgress::finish($matchday->id);
    expect(array_unique(array_values($states())))->toBe(['done'])
        ->and(RecalcProgress::snapshot($matchday->id))->toMatchArray(['percent' => 100, 'status' => 'done', 'message' => 'Settled.'])
        ->and(RecalcProgress::active($matchday->id))->toBeFalse();
    RecalcProgress::forget($matchday->id);
});

test('a failed step is marked on the finished list', function () {
    [$matchday] = recalcSetup();
    app(SaveMatchdayResult::class)->saveScore($matchday, 2, 1);
    app()->bind(AwardHallOfFame::class, fn () => throw new RuntimeException('no connection'));

    RecalcProgress::start($matchday->id);

    $snapshot = RecalcProgress::snapshot($matchday->id);
    expect($snapshot['status'])->toBe('done')
        ->and(array_column($snapshot['stages'], 'state', 'key'))->toMatchArray(['points' => 'done', 'hall_of_fame' => 'failed', 'stars' => 'done', 'badges' => 'failed'])
        ->and($snapshot['message'])->toContain(__('Some statistics are not updated yet. The game will try again in a few minutes.'));
    RecalcProgress::forget($matchday->id);
});

test('the matchday page picks up a running recalculation after a reload and shows the result', function () {
    [$matchday] = recalcSetup();
    PermissionModel::findOrCreate(Permission::SeasonEdit->value, 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo(Permission::SeasonEdit->value);
    $matchday->update(['lech_match_id' => LechMatch::create(['opponent' => 'Legia', 'is_home' => true, 'kickoff_at' => $matchday->kickoff_at])->id]);
    app(SaveMatchdayResult::class)->saveScore($matchday, 2, 1);
    RecalcProgress::set($matchday->id, 2, 'Queue', 'queued');

    $report = Livewire::actingAs($admin)->test('pages::dashboard.match-report', ['lechMatchId' => $matchday->lech_match_id, 'matchdayId' => $matchday->id])
        ->assertSet('recalcRunning', true)
        ->assertSeeHtml('data-recalc="queued"');
    Livewire::actingAs($admin)->test('pages::dashboard.matchday-wizard')
        ->assertSet('recalcRunning', true)
        ->assertSeeHtml('data-recalc="queued"');

    RecalcProgress::start($matchday->id);

    $report->call('checkRecalc')
        ->assertSet('recalcRunning', false)
        ->assertSeeHtml('data-recalc="done"')
        ->assertDispatched('recalc-finished');
    RecalcProgress::forget($matchday->id);
});
