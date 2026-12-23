<?php

use App\Enums\MatchCompetition;
use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\LechMatch;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\Tip;
use App\Models\User;
use App\Support\MatchdayGraphics;

// Kolejka meczów (19.12.2026): kolejki według dat, sparing na swoje miejsce, mecz wypchnięty z sezonu czeka z typami.

function scheduleMatch(string $opponent, string $kickoff, MatchCompetition $competition = MatchCompetition::EuropaLeague): LechMatch
{
    return LechMatch::create(['opponent' => $opponent, 'is_home' => true, 'competition' => $competition->value, 'kickoff_at' => $kickoff, 'postponed' => false]);
}

function scheduleTip(Matchday $matchday): Tip
{
    return Tip::create(['matchday_id' => $matchday->id, 'user_id' => User::factory()->create()->id, 'lech_goals' => 2, 'opponent_goals' => 1, 'saved_at' => now()]);
}

/**
 * Pełny sezon: kolejki 1-7 rozegrane, 8 i 9 to mecze Ligi Europy z typami.
 *
 * @return array{0: Season, 1: Matchday, 2: Matchday}
 */
function fullSeasonWithEuropaLeague(): array
{
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);

    for ($n = 1; $n <= 7; $n++) {
        Matchday::create(['season_id' => $season->id, 'number' => $n, 'opponent' => 'Rywal '.$n, 'kickoff_at' => now()->subDays(60 - $n * 7), 'status' => MatchdayStatus::Played->value]);
    }

    $first = Matchday::create(['season_id' => $season->id, 'number' => 8]);
    $first->assignMatch(scheduleMatch('Rywal LE 1', now()->addDays(30)->toDateTimeString()));
    $first->publish();

    $second = Matchday::create(['season_id' => $season->id, 'number' => 9]);
    $second->assignMatch(scheduleMatch('Rywal LE 2', now()->addDays(37)->toDateTimeString()));
    $second->publish();

    return [$season, $first, $second];
}

test('a friendly before the Europa League matches takes matchday 8 and pushes the last match out of the season with its tips', function () {
    [$season, $first, $second] = fullSeasonWithEuropaLeague();
    $firstTip = scheduleTip($first);
    $secondTip = scheduleTip($second);

    $result = $season->placeMatch(scheduleMatch('Sparingpartner', now()->addDays(20)->toDateTimeString(), MatchCompetition::Friendly));

    expect($result['matchday']->number)->toBe(8)
        ->and($result['matchday']->opponent)->toBe('Sparingpartner')
        ->and($result['dropped'])->toContain('Rywal LE 2');

    // Pierwszy mecz LE przeszedł na 9 razem z typem.
    expect($first->fresh()->number)->toBe(9)
        ->and($first->fresh()->season_id)->toBe($season->id)
        ->and($firstTip->fresh()->matchday_id)->toBe($first->id);

    // Drugi mecz LE czeka poza sezonem, jego typ został.
    expect($second->fresh()->season_id)->toBeNull()
        ->and($secondTip->fresh())->not->toBeNull()
        ->and($secondTip->fresh()->matchday_id)->toBe($second->id);

    expect(Matchday::where('season_id', $season->id)->count())->toBe(Matchday::PER_SEASON);
});

test('a parked match becomes matchday 1 of the next season with its tips', function () {
    [$season, , $second] = fullSeasonWithEuropaLeague();
    $tip = scheduleTip($second);
    $season->placeMatch(scheduleMatch('Sparingpartner', now()->addDays(20)->toDateTimeString(), MatchCompetition::Friendly));

    $next = Season::create(['number' => 2, 'status' => SeasonStatus::Draft->value]);
    $next->createMissingMatchdays();

    $adopted = $second->fresh();
    expect($adopted->season_id)->toBe($next->id)
        ->and($adopted->number)->toBe(1)
        ->and($tip->fresh()->matchday_id)->toBe($second->id)
        ->and(Matchday::where('season_id', $next->id)->count())->toBe(Matchday::PER_SEASON)
        ->and(Matchday::whereNull('season_id')->count())->toBe(0);
});

test('a match later than every match of a full season waits for the next season', function () {
    [$season, $first, $second] = fullSeasonWithEuropaLeague();

    $result = $season->placeMatch(scheduleMatch('Później', now()->addDays(50)->toDateTimeString(), MatchCompetition::League));

    expect($result['matchday'])->toBeNull()
        ->and($first->fresh()->number)->toBe(8)
        ->and($second->fresh()->number)->toBe(9)
        ->and($second->fresh()->season_id)->toBe($season->id);
});

test('a match goes to an empty matchday and matchdays follow the dates', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $europa = Matchday::create(['season_id' => $season->id, 'number' => 1]);
    $europa->assignMatch(scheduleMatch('Rywal LE', now()->addDays(30)->toDateTimeString()));
    $tip = scheduleTip($europa);
    $season->createMissingMatchdays();
    $season->createPlaceholderMatches();

    $result = $season->placeMatch(scheduleMatch('Sparingpartner', now()->addDays(10)->toDateTimeString(), MatchCompetition::Friendly));

    expect($result['matchday']->number)->toBe(1)
        ->and($result['dropped'])->toBeNull()
        ->and($europa->fresh()->number)->toBe(2)
        ->and($tip->fresh()->matchday_id)->toBe($europa->id);
});

test('a new date in the calendar reorders the matchdays and tips stay with their match', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $a = Matchday::create(['season_id' => $season->id, 'number' => 1]);
    $a->assignMatch($matchA = scheduleMatch('Rywal A', now()->addDays(10)->toDateTimeString()));
    $b = Matchday::create(['season_id' => $season->id, 'number' => 2]);
    $b->assignMatch(scheduleMatch('Rywal B', now()->addDays(20)->toDateTimeString()));
    $tip = scheduleTip($a);

    $matchA->update(['kickoff_at' => now()->addDays(25)]);
    $warning = $matchA->syncMatchday();

    expect($a->fresh()->number)->toBe(2)
        ->and($b->fresh()->number)->toBe(1)
        ->and($tip->fresh()->matchday_id)->toBe($a->id)
        ->and($warning)->not->toBeNull();
});

// Grafika „Zmiana w kolejce” (23.12.2026): kolejka pamięta mecz, który był na jej miejscu, i dokąd on przeszedł.
test('a friendly that takes the place of a planned match remembers it for the matchday change graphic', function () {
    [$season, $first, $second] = fullSeasonWithEuropaLeague();

    $result = $season->placeMatch(scheduleMatch('Kotwica Kórnik', now()->addDays(20)->toDateTimeString(), MatchCompetition::Friendly));
    $change = MatchdayGraphics::change($result['matchday']);

    expect($change)->not->toBeNull()
        ->and($change['opponent'])->toBe('Rywal LE 1')
        ->and($change['moved_to'])->toBe(9)
        ->and($change['next_season'])->toBeFalse();

    // Na 9. miejscu pierwszy mecz LE wypchnął drugi, który czeka na następny sezon.
    $moved = MatchdayGraphics::change($first->fresh());
    expect($moved['opponent'])->toBe('Rywal LE 2')
        ->and($moved['next_season'])->toBeTrue();
});

test('another match assigned to a filled matchday remembers the previous one', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $matchday = Matchday::create(['season_id' => $season->id, 'number' => 1]);
    $matchday->assignMatch(scheduleMatch('Torreense', now()->addDays(10)->toDateTimeString(), MatchCompetition::Friendly));

    expect(MatchdayGraphics::change($matchday->fresh()))->toBeNull();

    $matchday->assignMatch(scheduleMatch('Kotwica Kórnik', now()->addDays(9)->toDateTimeString(), MatchCompetition::Friendly));
    $change = MatchdayGraphics::change($matchday->fresh());

    expect($change['opponent'])->toBe('Torreense')
        ->and($change['moved_to'])->toBeNull();
});
