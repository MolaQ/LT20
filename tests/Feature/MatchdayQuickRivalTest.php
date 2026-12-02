<?php

use App\Enums\Permission;
use App\Enums\SeasonStatus;
use App\Models\Rival;
use App\Models\Season;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;

// Szybkie dodanie rywala z formularza kolejki (2.12.2026): barwy bez wychodzenia do panelu Rywale.

function mqrAdmin(): User
{
    PermissionModel::findOrCreate(Permission::SeasonEdit->value, 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo(Permission::SeasonEdit->value);

    return $admin;
}

test('a new rival gets its colours straight from the matchday form', function () {
    Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);

    Livewire::actingAs(mqrAdmin())->test('pages::dashboard.matchdays')
        ->set('opponent', 'Klub  Nowy ABC')
        ->call('quickRival', ['#FFFF00', '#0000ff']);

    $rival = Rival::where('name', 'Klub Nowy ABC')->first();
    expect($rival)->not->toBeNull()
        ->and($rival->colors)->toBe(['#ffff00', '#0000ff']);
});

test('quick rival refuses bad colours', function () {
    Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);

    Livewire::actingAs(mqrAdmin())->test('pages::dashboard.matchdays')
        ->set('opponent', 'Klub Testowy XYZ')
        ->call('quickRival', ['red']);

    expect(Rival::where('name', 'Klub Testowy XYZ')->exists())->toBeFalse();
});
