<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\Tip;
use App\Models\User;
use App\Support\RivalPages;

// Strony rywali Lecha, typy kibiców przed meczem i widżet dla stron kibiców (25.12.2026).

function rivalSeason(): Season
{
    return Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
}

function rivalTip(Matchday $matchday, int $lech, int $opponent, ?User $user = null): void
{
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => ($user ?? User::factory()->create())->id, 'lech_goals' => $lech, 'opponent_goals' => $opponent, 'saved_at' => now()]);
}

test('the rival page shows the next match with the fan split, without the popular score before kick-off', function () {
    $next = Matchday::create(['season_id' => rivalSeason()->id, 'number' => 1, 'opponent' => 'Legia Warszawa', 'is_home' => true, 'kickoff_at' => now()->addDays(2)]);
    rivalTip($next, 2, 1);
    rivalTip($next, 3, 0);
    rivalTip($next, 1, 1);
    rivalTip($next, 0, 1);

    $crowd = RivalPages::crowd($next);
    expect($crowd)->toMatchArray(['count' => 4, 'lech' => 50, 'draw' => 25, 'opponent' => 25, 'popular' => null]);

    $this->get(route('rivals', ['slug' => 'legia-warszawa']))
        ->assertOk()
        ->assertSee('Legia Warszawa')
        ->assertSee('50%')
        ->assertSee('SportsEvent', false);
});

test('after the match everyone sees the most common score and the best tipsters with a team name', function () {
    $season = rivalSeason();
    $played = Matchday::create(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Lech Rywal', 'is_home' => false, 'kickoff_at' => now()->subDay(),
        'status' => MatchdayStatus::Played->value, 'lech_goals' => 2, 'opponent_goals' => 0]);
    $named = User::factory()->create(['team_name' => 'Kolejorz Kaczory']);
    $hidden = User::factory()->create(['team_name' => null]);
    rivalTip($played, 2, 0, $named);
    rivalTip($played, 2, 0, $hidden);
    rivalTip($played, 1, 1);

    expect(RivalPages::crowd($played)['popular'])->toBe('0:2')
        ->and(RivalPages::crowd($played)['exact'])->toBe(2);

    $best = RivalPages::bestTipsters(RivalPages::matches('lech-rywal'));
    expect($best)->toHaveCount(1)
        ->and($best[0]['user']->id)->toBe($named->id)
        ->and($best[0]['points'])->toBe(3);
});

test('an unknown rival is not found and the list links every rival', function () {
    Matchday::create(['season_id' => rivalSeason()->id, 'number' => 1, 'opponent' => 'Górnik Zabrze', 'is_home' => true, 'kickoff_at' => now()->addDay()]);

    $this->get(route('rivals', ['slug' => 'nie-ma-takiego']))->assertNotFound();
    $this->get(route('rivals'))->assertOk()->assertSee(route('rivals', ['slug' => 'gornik-zabrze']), false);
    $this->get(route('sitemap'))->assertSee(route('rivals', ['slug' => 'gornik-zabrze']), false);
});

test('the widget can be framed on other sites and links to the game with its own source', function () {
    Matchday::create(['season_id' => rivalSeason()->id, 'number' => 1, 'opponent' => 'Legia Warszawa', 'is_home' => true, 'kickoff_at' => now()->addDays(2)]);

    $this->get(route('widget.frame'))
        ->assertOk()
        ->assertHeader('Content-Security-Policy', 'frame-ancestors *')
        ->assertSee('Legia Warszawa')
        ->assertSee('utm_source=widzet', false);

    $this->get(route('widget'))->assertOk()->assertSee(route('widget.frame'), false);
});
