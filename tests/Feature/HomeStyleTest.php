<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\Season;
use Livewire\Livewire;

// Nowy styl strony głównej: pasek meczów Lecha nad tablicą kolejki.

test('the match strip shows every matchday of the season, unfilled ones empty', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $make = fn (int $number, string $opponent, bool $played) => Matchday::create([
        'season_id' => $season->id, 'number' => $number, 'opponent' => $opponent, 'is_home' => true, 'is_draft' => false,
        'kickoff_at' => $played ? now()->subWeeks(4 - $number) : now()->addWeeks($number),
        'status' => ($played ? MatchdayStatus::Played : MatchdayStatus::Planned)->value,
        'lech_goals' => $played ? 2 : null, 'opponent_goals' => $played ? 1 : null,
    ]);
    $make(1, 'Legia', true);
    $make(2, 'Wisła', true);
    $make(3, 'Pogoń', true);
    $make(4, 'Raków', false);
    $make(5, 'Górnik', false);
    $make(6, 'Cracovia', false);
    Matchday::create(['season_id' => $season->id, 'number' => 7, 'opponent' => 'Widzew', 'kickoff_at' => now()->addWeeks(7), 'is_draft' => true]);

    $page = Livewire::test('pages::home.welcome');

    expect($page->instance()->strip->map(fn ($m) => $m?->opponent)->all())
        ->toBe([1 => 'Legia', 2 => 'Wisła', 3 => 'Pogoń', 4 => 'Raków', 5 => 'Górnik', 6 => 'Cracovia', 7 => null, 8 => null, 9 => null]);
    $page->assertSee('Górnik')->assertSee('To be confirmed')->assertDontSee('Widzew');
});
