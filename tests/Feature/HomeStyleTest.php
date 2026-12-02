<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\Season;
use Livewire\Livewire;

// Nowy styl strony głównej: pasek meczów Lecha nad tablicą kolejki.

test('the match strip shows the last results and the next Lech matches', function () {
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

    $page = Livewire::test('pages::home.welcome');

    expect($page->instance()->strip->pluck('opponent')->all())->toBe(['Wisła', 'Pogoń', 'Raków', 'Górnik']);
    $page->assertSee('Górnik');
});
