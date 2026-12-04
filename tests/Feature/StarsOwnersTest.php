<?php

use App\Models\LechPlayer;
use App\Models\User;
use App\Support\GameStars;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

// Gwiazdy gry: strona zawodnika („Gdzie gra najlepiej?”) pokazuje drużyny, które go wystawiały, a filtr „tylko wychowankowie” zawęża tabelę.

function starRow(User $user, LechPlayer $player, float $experience, ?float $winPct, float $contribution, int $fielded = 5): void
{
    DB::table('star_stats')->insert(['season_id' => 0, 'user_id' => $user->id, 'lech_player_id' => $player->id,
        'position' => $player->position->value, 'fielded' => $fielded, 'experience' => $experience, 'win_pct' => $winPct,
        'won' => 2, 'games' => 5, 'contribution' => $contribution]);
}

test('the player page ranks his teams by experience, win rate and contribution', function () {
    $agnero = LechPlayer::create(['name' => 'Agnero', 'number' => 7, 'position' => 'midfielder']);
    [$a, $b, $c] = [User::factory()->create(['team_name' => 'Wolni']), User::factory()->create(['team_name' => 'Skuteczni']), User::factory()->create(['team_name' => 'Weterani'])];
    starRow($a, $agnero, 10, 40, 9);
    starRow($b, $agnero, 10, 80, 3);
    starRow($c, $agnero, 20, null, 1);

    $page = Livewire::test('pages::star-player', ['slug' => $agnero->id.'-agnero']);

    expect(array_column($page->instance()->teams, 'club'))->toBe(['Weterani', 'Skuteczni', 'Wolni']);
    $page->assertSee(__('Where does he play'));
    $this->get(route('stars.player', $agnero->id.'-agnero'))->assertOk();
});

test('the academy filter keeps only academy players', function () {
    $user = User::factory()->create(['team_name' => 'Akademicy']);
    starRow($user, LechPlayer::create(['name' => 'Wychowanek Testowy', 'number' => 30, 'position' => 'defender', 'is_academy' => true]), 5, 50, 4);
    starRow($user, LechPlayer::create(['name' => 'Gwiazdor Kupiony', 'number' => 10, 'position' => 'forward']), 5, 50, 8);

    $names = collect(Livewire::test('pages::stars')->set('academy', 1)->instance()->pageItems->items())->pluck('name')->all();

    expect($names)->toBe(['Wychowanek Testowy']);
});

test('the table starts sorted by experience, then win rate, then contribution', function () {
    $player = LechPlayer::create(['name' => 'Palma', 'number' => 77, 'position' => 'midfielder']);
    [$a, $b, $c] = [User::factory()->create(['team_name' => 'Dorobkowi']), User::factory()->create(['team_name' => 'Wygrani']), User::factory()->create(['team_name' => 'Doświadczeni'])];
    starRow($a, $player, 10, 40, 9);
    starRow($b, $player, 10, 80, 3);
    starRow($c, $player, 20, null, 1);

    $clubs = collect(Livewire::test('pages::stars')->instance()->pageItems->items())->pluck('club')->all();

    expect($clubs)->toBe(['Doświadczeni', 'Wygrani', 'Dorobkowi']);
});

test('equal teams with fewer appearances come first', function () {
    $player = LechPlayer::create(['name' => 'Palma', 'number' => 77, 'position' => 'midfielder']);
    [$a, $b] = [User::factory()->create(['team_name' => 'Częsci']), User::factory()->create(['team_name' => 'Rzadcy'])];
    starRow($a, $player, 10, 50, 4, 4);
    starRow($b, $player, 10, 50, 4, 2);

    $clubs = collect(Livewire::test('pages::stars')->instance()->pageItems->items())->pluck('club')->all();

    expect($clubs)->toBe(['Rzadcy', 'Częsci']);
});

test('the best win rate leader needs half the matches of the busiest pair, then has the highest percentage and a bigger contribution', function () {
    $player = LechPlayer::create(['name' => 'Palma', 'number' => 77, 'position' => 'midfielder']);
    $row = fn (string $team, float $pct, int $games, float $contribution) => DB::table('star_stats')->insert([
        'season_id' => 0, 'user_id' => User::factory()->create(['team_name' => $team])->id, 'lech_player_id' => $player->id,
        'position' => 'midfielder', 'fielded' => $games, 'won' => (int) round($games * $pct / 100), 'games' => $games,
        'win_pct' => $pct, 'contribution' => $contribution, 'experience' => 1]);
    $row('Sześćdziesiąt', 60, 12, 9);
    $row('Mało meczów', 100, 5, 9);
    $row('Mniejszy dorobek', 100, 8, 1);
    $row('Większy dorobek', 100, 8, 5);

    $summary = GameStars::summary(null);
    expect($summary['min_games'])->toBe(6)
        ->and($summary['leaders']['win_pct']['club'])->toBe('Większy dorobek');
});

test('tied leaders are ordered like the player page: experience, then win rate', function () {
    $pereira = LechPlayer::create(['name' => 'Pereira', 'number' => 2, 'position' => 'defender']);
    $row = fn (string $team, float $experience, float $pct) => DB::table('star_stats')->insert([
        'season_id' => 0, 'user_id' => User::factory()->create(['team_name' => $team])->id, 'lech_player_id' => $pereira->id,
        'position' => 'defender', 'fielded' => 5, 'clean_sheets' => 2, 'won' => (int) round($pct / 20), 'games' => 5,
        'win_pct' => $pct, 'contribution' => 2, 'experience' => $experience]);
    $row('Kaczory', 12, 0);
    $row('Mechan', 12, 40);
    $row('Hewra', 9, 100);

    expect(GameStars::summary(null)['leaders']['clean_sheets']['club'])->toBe('Mechan');
});
