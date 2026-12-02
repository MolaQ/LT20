<?php

use App\Enums\MatchdayStatus;
use App\Enums\Permission;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;

// Nowy wygląd stron dnia meczowego w panelu (2.12.2026): baner z liczbami kolejki.

function amsAdmin(): User
{
    PermissionModel::findOrCreate(Permission::SeasonEdit->value, 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo(Permission::SeasonEdit->value);

    return $admin;
}

test('the matchday wizard banner counts done steps and tips', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    Matchday::create(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Legia', 'kickoff_at' => now()->addDay(), 'status' => MatchdayStatus::Planned->value]);

    Livewire::actingAs(amsAdmin())->test('pages::dashboard.matchday-wizard')
        ->assertSee('Steps done')
        ->assertSee('Legia');
});

test('the questions banner shows how full the sets are', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Planned->value]);

    Livewire::actingAs(amsAdmin())->test('pages::dashboard.questions')
        ->assertSee('Full sets')
        ->assertSee('Settled questions');
});

test('the results banner counts played matchdays', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Played->value]);
    Matchday::create(['season_id' => $season->id, 'number' => 2, 'status' => MatchdayStatus::Planned->value]);

    Livewire::actingAs(amsAdmin())->test('pages::dashboard.results')
        ->assertSee('Played matchdays')
        ->assertSee('1/2');
});
