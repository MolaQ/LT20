<?php

use App\Enums\Permission;
use App\Enums\PlayerStatus;
use App\Models\LechMatch;
use App\Models\LechPlayer;
use App\Models\MatchAppearance;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;

// Protokół meczu na telefon: skład z poprzedniego meczu i zakładki pod wynikiem.

function reportAdmin(): User
{
    PermissionModel::findOrCreate(Permission::SeasonEdit->value, 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo(Permission::SeasonEdit->value);

    return $admin;
}

test('an empty line-up can be copied from the previous match without excluded players', function () {
    $previous = LechMatch::create(['opponent' => 'Legia', 'kickoff_at' => now()->subWeek()]);
    $match = LechMatch::create(['opponent' => 'Wisła', 'kickoff_at' => now()->subDay()]);
    $keeper = LechPlayer::create(['name' => 'Bartosz Mrozek', 'number' => 1, 'position' => 'goalkeeper']);
    $striker = LechPlayer::create(['name' => 'Mikael Ishak', 'number' => 9, 'position' => 'forward']);
    $gone = LechPlayer::create(['name' => 'Ktoś Odszedł', 'number' => 77, 'position' => 'forward']);
    MatchAppearance::create(['lech_match_id' => $previous->id, 'lech_player_id' => $keeper->id, 'started' => true, 'on_slot' => 0, 'off_slot' => 4]);
    MatchAppearance::create(['lech_match_id' => $previous->id, 'lech_player_id' => $striker->id, 'started' => false, 'on_slot' => 3, 'off_slot' => 4]);
    MatchAppearance::create(['lech_match_id' => $previous->id, 'lech_player_id' => $gone->id, 'started' => true, 'on_slot' => 0, 'off_slot' => 4]);
    $gone->update(['status' => PlayerStatus::Excluded->value]);

    Livewire::actingAs(reportAdmin())->test('pages::dashboard.match-report', ['lechMatchId' => $match->id])
        ->assertSee('Wisła')
        ->call('copyPreviousLineup')
        ->assertDispatched('ui-toast');

    $copied = MatchAppearance::where('lech_match_id', $match->id)->get()->keyBy('lech_player_id');
    expect($copied->keys()->sort()->values()->all())->toBe([$keeper->id, $striker->id])
        ->and($copied[$keeper->id]->started)->toBeTrue()
        ->and($copied[$striker->id]->started)->toBeFalse()
        ->and($copied[$striker->id]->on_slot)->toBeNull();
});

test('the previous line-up is not copied over an existing one', function () {
    $previous = LechMatch::create(['opponent' => 'Legia', 'kickoff_at' => now()->subWeek()]);
    $match = LechMatch::create(['opponent' => 'Wisła', 'kickoff_at' => now()->subDay()]);
    $keeper = LechPlayer::create(['name' => 'Bartosz Mrozek', 'number' => 1, 'position' => 'goalkeeper']);
    $striker = LechPlayer::create(['name' => 'Mikael Ishak', 'number' => 9, 'position' => 'forward']);
    MatchAppearance::create(['lech_match_id' => $previous->id, 'lech_player_id' => $keeper->id, 'started' => true, 'on_slot' => 0, 'off_slot' => 4]);
    MatchAppearance::create(['lech_match_id' => $match->id, 'lech_player_id' => $striker->id, 'started' => true, 'on_slot' => 0, 'off_slot' => 4]);

    Livewire::actingAs(reportAdmin())->test('pages::dashboard.match-report', ['lechMatchId' => $match->id])
        ->call('copyPreviousLineup');

    expect(MatchAppearance::where('lech_match_id', $match->id)->pluck('lech_player_id')->all())->toBe([$striker->id]);
});
