<?php

use App\Enums\Permission;
use App\Models\LechMatch;
use App\Models\LechPlayer;
use App\Models\User;
use App\Support\RosterImport;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;

// Import kadry i terminarza z wklejonego tekstu (etap 4, 10.12.2026).

function rosterEditor(): User
{
    PermissionModel::findOrCreate(Permission::SeasonEdit->value, 'web');
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::SeasonEdit->value);

    return $user;
}

test('the squad is parsed from text with errors per line', function () {
    $rows = RosterImport::parseSquad("Nr; Nazwisko; Pozycja\n1; Jan Kowalski; BR\n43\tPiotr Wiśniewski\tpomocnik\ttak\nAdam Nowak, OBR\n7; Bez Pozycji; XYZ\n\n");

    expect($rows)->toHaveCount(4)
        ->and($rows[0]['data'])->toBe(['name' => 'Jan Kowalski', 'number' => 1, 'position' => 'goalkeeper', 'is_academy' => false])
        ->and($rows[1]['data'])->toMatchArray(['number' => 43, 'position' => 'midfielder', 'is_academy' => true])
        ->and($rows[2]['data'])->toMatchArray(['name' => 'Adam Nowak', 'number' => null, 'position' => 'defender'])
        ->and($rows[3]['error'])->not->toBeNull();
});

test('importing the squad adds new players and updates the same name', function () {
    LechPlayer::create(['name' => 'Jan Kowalski', 'number' => 12, 'position' => 'goalkeeper']);

    $result = RosterImport::importSquad("1; jan kowalski; BR\n9; Marek Zieliński; NAP\nzły wiersz; XYZ");

    expect($result)->toBe(['created' => 1, 'updated' => 1])
        ->and(LechPlayer::where('name', 'Jan Kowalski')->value('number'))->toBe(1)
        ->and(LechPlayer::count())->toBe(2);
});

test('the calendar is parsed and imported without duplicates', function () {
    $text = "14.12.2026 18:00; Rywal FC; D; liga\n2026-12-20 20:30; Drugi Rywal; W; PP\n18.02.2027; Klub z Europy; wyjazd; LK\n?; Bez Terminu; D\nzła data; Ktoś; D";
    $rows = RosterImport::parseCalendar($text);

    expect(collect($rows)->whereNull('error'))->toHaveCount(4)
        ->and($rows[0]['data']['kickoff_at']->format('Y-m-d H:i'))->toBe('2026-12-14 18:00')
        ->and($rows[1]['data'])->toMatchArray(['is_home' => false, 'competition' => 'polish_cup'])
        ->and($rows[2]['data']['kickoff_at']->format('H:i'))->toBe('12:00')
        ->and($rows[3]['data']['kickoff_at'])->toBeNull()
        ->and($rows[4]['error'])->not->toBeNull();

    expect(RosterImport::importCalendar($text))->toMatchArray(['created' => 4, 'updated' => 0]);
    expect(RosterImport::importCalendar('14.12.2026 20:30; Rywal FC; D; liga'))->toMatchArray(['created' => 0, 'updated' => 1])
        ->and(LechMatch::where('opponent', 'Rywal FC')->sole()->kickoff_at->format('H:i'))->toBe('20:30');
});

test('an editor imports the squad from the panel', function () {
    Livewire::actingAs(rosterEditor())->test('pages::dashboard.lech-squad')
        ->call('openImport')
        ->set('importText', "1; Jan Kowalski; BR\n9; Marek Zieliński; XYZ")
        ->call('previewImport')
        ->assertSet('importRows.0.error', null)
        ->assertSee('Jan Kowalski')
        ->call('runImport');

    expect(LechPlayer::pluck('name')->all())->toBe(['Jan Kowalski']);
});

test('the import needs the season edit permission', function () {
    Livewire::actingAs(User::factory()->create())->test('pages::dashboard.lech-calendar')->call('openImport')->assertForbidden();
});
