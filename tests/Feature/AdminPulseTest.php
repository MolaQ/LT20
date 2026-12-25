<?php

use App\Enums\MatchdayStatus;
use App\Enums\Permission;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\Tip;
use App\Models\User;
use App\Support\AdminAlerts;
use App\Support\AdminPulse;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;

// Pulpit panelu: tydzień do tygodnia, krzywa typów na żywo i kroki dnia meczowego.

function pulseMatchday(): Matchday
{
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);

    return Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Planned->value,
        'opponent' => 'Legia', 'kickoff_at' => now()->addHours(4), 'is_draft' => false]);
}

test('week to week counts tips, tipping players and new accounts in 7-day windows', function () {
    $matchday = pulseMatchday();
    [$a, $b] = User::factory()->count(2)->create(['created_at' => now()->subDays(10)]);
    User::factory()->create(['created_at' => now()->subDay()]);
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => $a->id, 'lech_goals' => 2, 'opponent_goals' => 0, 'saved_at' => now()->subDays(2)]);
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => $b->id, 'lech_goals' => 1, 'opponent_goals' => 1, 'saved_at' => now()->subDays(9)]);

    $weeks = AdminPulse::weeks();

    expect($weeks['tips'])->toBe([0, 0, 1, 1])
        ->and($weeks['players'])->toBe([0, 0, 1, 1])
        ->and($weeks['accounts'][3])->toBe(1)
        ->and($weeks['accounts'][2])->toBe(2)
        ->and(AdminPulse::change([10, 10, 10, 12]))->toBe(20)
        ->and(AdminPulse::change([0, 0, 0, 5]))->toBeNull();
});

test('the live tips curve grows hour by hour up to now', function () {
    $matchday = pulseMatchday();
    $user = User::factory()->create();
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => $user->id, 'lech_goals' => 2, 'opponent_goals' => 0, 'saved_at' => now()->subHours(3)]);

    $curve = AdminPulse::tipsCurve($matchday);

    expect($curve['points'])->toHaveCount(AdminPulse::CURVE_HOURS + 1)
        ->and($curve['points'][0])->toBe(0)
        ->and(end($curve['points']))->toBe(1)
        ->and($curve['total'])->toBe(1);
});

test('match day steps mark what is done and what comes now', function () {
    $matchday = pulseMatchday();

    $steps = collect(AdminPulse::steps($matchday))->pluck('state', 'key');

    expect($steps['match'])->toBe('done')
        ->and($steps['publish'])->toBe('done')
        ->and($steps['questions'])->toBe('now')
        ->and($steps['tips'])->toBe('now')
        ->and($steps['settle'])->toBe('todo');
});

test('the dashboard shows today, week to week and the live tips card', function () {
    pulseMatchday();
    PermissionModel::findOrCreate(Permission::DashboardAccess->value, 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo(Permission::DashboardAccess->value);

    $this->actingAs($admin)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Tydzień do tygodnia')
        ->assertSee('Typy na żywo')
        ->assertSee('Legia');

    Livewire::actingAs($admin)->test('pages::dashboard.tips-live', ['matchdayId' => Matchday::first()->id])
        ->assertViewHas('live', fn (array $live) => $live['tips'] === 0)
        ->assertViewHas('curve', fn (array $curve) => $curve['total'] === 0);
});

test('only the nearest draft matchday gets an alert, with the number of other drafts and a link to it', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    foreach ([1, 2, 3] as $number) {
        Matchday::create(['season_id' => $season->id, 'number' => $number, 'status' => MatchdayStatus::Planned->value,
            'opponent' => 'Rywal '.$number, 'kickoff_at' => now()->addDays($number), 'is_draft' => true]);
    }

    $drafts = collect(AdminAlerts::all())->where('route', 'dashboard.matchday-wizard')->values();

    expect($drafts)->toHaveCount(1)
        ->and($drafts[0]['params'])->toBe(['kolejka' => 1])
        ->and($drafts[0]['detail'])->toContain('2');
});
