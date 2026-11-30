<?php

use App\Enums\MatchdayStatus;
use App\Enums\Permission;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;

// Podgląd typów w panelu: domyślnie pierwsza nierozliczona kolejka sezonu.

test('the tips overview opens on the first matchday that is not settled yet', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    foreach ([1 => MatchdayStatus::Played, 2 => MatchdayStatus::Played, 3 => MatchdayStatus::Planned, 4 => MatchdayStatus::Planned] as $number => $status) {
        Matchday::create(['season_id' => $season->id, 'number' => $number, 'opponent' => 'Legia', 'is_home' => true, 'kickoff_at' => now()->addDays($number), 'status' => $status->value]);
    }
    PermissionModel::findOrCreate(Permission::SeasonList->value, 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo(Permission::SeasonList->value);

    Livewire::actingAs($admin)->test('pages::dashboard.tips-overview')->assertSet('number', 3);
});
