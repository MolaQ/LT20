<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\Tip;
use App\Models\User;
use App\Support\HomeStats;

// Najskuteczniejszy typer (sezon i cała historia) oraz rotujące rankingi ciekawostek na stronie głównej.

/** @return array{0: Season, 1: array<int, Matchday>} */
function tipsterSeason(int $number, int $matchdays): array
{
    $season = Season::create(['number' => $number, 'status' => SeasonStatus::Active->value]);
    $list = [];
    foreach (range(1, $matchdays) as $n) {
        $list[] = Matchday::create(['season_id' => $season->id, 'number' => $n, 'opponent' => 'Rywal '.$n, 'is_home' => true,
            'kickoff_at' => now()->subWeeks(10 - $n), 'status' => MatchdayStatus::Played->value, 'lech_goals' => 1, 'opponent_goals' => 0]);
    }

    return [$season, $list];
}

function tipFor(User $user, Matchday $matchday, int $lech, int $opponent): void
{
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => $user->id, 'lech_goals' => $lech, 'opponent_goals' => $opponent, 'saved_at' => now()]);
}

test('the top tipster needs tips in 3 of 4 matchdays and ties go to more tips', function () {
    [$season, $mds] = tipsterSeason(1, 4);
    [$sure, $busy, $rare] = [User::factory()->create(['team_name' => 'Pewniak']), User::factory()->create(['team_name' => 'Pracuś']), User::factory()->create(['team_name' => 'Gość'])];

    // Pewniak: 3 z 3 (100%), Pracuś: 4 z 4 (100%, więcej typów), Gość: 2 z 2, ale poniżej progu 3 kolejek (3/4 z 4).
    foreach ([0, 1, 2] as $i) {
        tipFor($sure, $mds[$i], 2, 0);
    }
    foreach ($mds as $md) {
        tipFor($busy, $md, 1, 0);
    }
    tipFor($rare, $mds[0], 3, 1);
    tipFor($rare, $mds[1], 3, 1);

    $best = HomeStats::accuracy($season);

    expect($best['min'])->toBe(3)
        ->and(array_column($best['rows'], 'team'))->toBe(['Pracuś', 'Pewniak'])
        ->and($best['rows'][0]['percent'])->toBe(100);
});

test('the all-time ranking counts every season', function () {
    [$first, $old] = tipsterSeason(1, 2);
    [$second, $new] = tipsterSeason(2, 2);
    $user = User::factory()->create(['team_name' => 'Weteran']);
    tipFor($user, $old[0], 1, 0);
    tipFor($user, $old[1], 0, 1);
    tipFor($user, $new[0], 2, 1);
    tipFor($user, $new[1], 1, 0);

    $all = HomeStats::accuracy(null);

    expect($all['matchdays'])->toBe(4)
        ->and($all['min'])->toBe(3)
        ->and($all['rows'][0]['tips'])->toBe(4)
        ->and($all['rows'][0]['percent'])->toBe(75)
        ->and(HomeStats::accuracy($second)['rows'][0]['tips'])->toBe(2);
});

test('the season boards rank exact scores and the longest run of right outcomes', function () {
    [$season, $mds] = tipsterSeason(1, 3);
    $runner = User::factory()->create(['team_name' => 'Seria']);
    $sniper = User::factory()->create(['team_name' => 'Snajper']);
    foreach ($mds as $md) {
        tipFor($runner, $md, 2, 0);
    }
    tipFor($sniper, $mds[0], 1, 0);
    tipFor($sniper, $mds[2], 1, 0);

    $boards = collect(HomeStats::boards($season))->keyBy('key');

    expect($boards['exact']['rows'][0]['team'])->toBe('Snajper')
        ->and($boards['exact']['rows'][0]['value'])->toBe('2')
        ->and($boards['streak']['rows'][0]['team'])->toBe('Seria')
        ->and($boards['streak']['rows'][0]['value'])->toBe('3')
        ->and($boards->has('players'))->toBeFalse();
});
