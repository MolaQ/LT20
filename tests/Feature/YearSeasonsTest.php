<?php

use App\Enums\SeasonStatus;
use App\Models\HallOfFameAward;
use App\Models\News;
use App\Models\Season;
use App\Models\SystemEvent;
use App\Models\User;
use App\Support\AwardRace;
use App\Support\HallOfFame;
use App\Support\YearSeasons;
use Carbon\CarbonImmutable;

// Trofea pór roku: pory to pełne miesiące, zima zaczyna się w grudniu i trwa do końca lutego następnego roku.

test('a date falls into the season of the year by full months', function () {
    $at = fn (string $date) => YearSeasons::periodAt(CarbonImmutable::parse($date, 'Europe/Warsaw'));

    expect($at('2027-03-01 00:00')['season'])->toBe('spring')
        ->and($at('2027-05-31 23:59')['season'])->toBe('spring')
        ->and($at('2027-06-01 12:00')['trophy'])->toBe('season_summer')
        ->and($at('2026-11-30 20:30')['season'])->toBe('autumn')
        ->and($at('2026-12-01 18:00')['season'])->toBe('winter')
        ->and($at('2026-12-01 18:00')['year'])->toBe(2026)
        ->and($at('2027-02-28 18:00')['season'])->toBe('winter')
        ->and($at('2027-02-28 18:00')['year'])->toBe(2026);
});

test('a season of the year ends at the first moment of the next one', function () {
    $winter = YearSeasons::period('winter', 2026);

    expect($winter['start']->format('Y-m-d H:i'))->toBe('2026-12-01 00:00')
        ->and($winter['end']->format('Y-m-d H:i'))->toBe('2027-03-01 00:00');
});

test('the four trophies have names in the trophy cabinet', function () {
    $names = HallOfFame::trophies();

    foreach (YearSeasons::TROPHIES as $key) {
        expect($names)->toHaveKey($key);
    }
});

test('the race for the awards has a tab for the current season of the year', function () {
    $trophy = YearSeasons::current(CarbonImmutable::now())['trophy'];

    expect(AwardRace::keys())->toContain($trophy)
        ->and(AwardRace::meta())->toHaveKey($trophy)
        ->and(YearSeasons::periodLabel(YearSeasons::period('winter', 2026)))->toBe(__('winter').' 2026/27');
});

test('a seasons of the year winner is listed and announced once in the game news', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $user = User::factory()->create(['team_name' => 'Kolejorz Team']);
    HallOfFameAward::create(['season_id' => $season->id, 'user_id' => $user->id, 'kind' => 'season_autumn', 'trophy' => 'season_autumn', 'points' => 0,
        'meta' => ['period' => 'autumn 2026', 'points' => 21, 'exact' => 3, 'diff' => 5, 'tips' => 9]]);

    $honours = YearSeasons::honours();

    expect($honours)->toHaveCount(1)
        ->and($honours[0]['trophy'])->toBe('season_autumn')
        ->and($honours[0]['winners'][0]['name'])->toBe('Kolejorz Team')
        ->and($honours[0]['winners'][0]['points'])->toBe(21)
        ->and(YearSeasons::announce())->toBe(1)
        ->and(YearSeasons::announce())->toBe(0)
        ->and(SystemEvent::where('message', YearSeasons::FEED_MESSAGE)->count())->toBe(1)
        ->and(YearSeasons::articles())->toBe(1)
        ->and(YearSeasons::articles())->toBe(0)
        ->and(News::where('kind', News::SEASON_TROPHY)->value('title'))->toContain('Kolejorz Team');
});
