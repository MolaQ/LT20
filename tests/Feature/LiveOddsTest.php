<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Support\LiveOdds;

// Szanse na zwycięstwo w pojedynku na żywo: czas do końca, zawodnicy na boisku, czyste konta i pytania pół na pół.

function oddsMatchday(int $minutesAgo): Matchday
{
    $season = Season::firstOrCreate(['number' => 1], ['status' => SeasonStatus::Active->value]);

    return Matchday::create(['season_id' => $season->id, 'number' => Matchday::count() + 1, 'opponent' => 'Legia', 'is_home' => true,
        'kickoff_at' => now()->subMinutes($minutesAgo), 'status' => MatchdayStatus::Planned->value]);
}

/**
 * @param  list<array{0: string, 1: string, 2?: int, 3?: int}>  $players  [pozycja, stan, atak, obrona]
 * @param  array{attack?: list<array<string, mixed>>, defense?: list<array<string, mixed>>}  $questions
 * @return array<string, mixed>
 */
function oddsSide(?array $tip, array $players = [], array $questions = []): array
{
    return [
        'name' => 'X',
        'numbers' => ['tip_score' => $tip, 'own_goals' => 0],
        'players' => array_map(fn ($p) => ['position' => $p[0], 'status' => $p[1], 'attack' => $p[2] ?? 0, 'defense' => $p[3] ?? 0], $players),
        'questions' => ['attack' => $questions['attack'] ?? [], 'defense' => $questions['defense'] ?? []],
        'experience' => 0.0,
        'tip_order' => null,
    ];
}

test('a settled duel at full time is certain', function () {
    $matchday = oddsMatchday(120);
    $panel = ['tiebreak' => false, 'home' => oddsSide([2, 1], [['forward', 'played', 1]]), 'away' => oddsSide([0, 2])];

    expect(LiveOdds::duel($matchday, $panel, [2, 1], 'full_time'))->toMatchArray(['win' => 100, 'draw' => 0, 'loss' => 0]);
});

test('forwards on the pitch raise the chances more than defenders', function () {
    $matchday = oddsMatchday(10);
    $forwards = ['tiebreak' => false, 'home' => oddsSide([1, 1], [['forward', 'played'], ['forward', 'played']]), 'away' => oddsSide([1, 1], [['defender', 'played'], ['defender', 'played']])];

    $odds = LiveOdds::duel($matchday, $forwards, [0, 0], 'first_half');

    expect($odds['win'])->toBeGreaterThan($odds['loss'])
        ->and($odds['win'] + $odds['draw'] + $odds['loss'])->toBe(100)
        ->and($odds['per_goal'][0])->toBeGreaterThan($odds['per_goal'][1]);
});

test('clean sheet points are safer the less time Lech has to concede', function () {
    // Trzech obrońców z czystym kontem (po 2 punkty obrony) przeciw rywalowi z 4 punktami ataku.
    $panel = ['tiebreak' => false, 'home' => oddsSide(null, [['defender', 'played', 0, 2], ['defender', 'played', 0, 2], ['defender', 'played', 0, 2]]), 'away' => oddsSide(null, [['forward', 'played', 4]])];

    $early = LiveOdds::duel(oddsMatchday(5), $panel, [0, 0], 'first_half');
    $late = LiveOdds::duel(oddsMatchday(105), $panel, [0, 0], 'second_half');

    expect($late['loss'])->toBeLessThan($early['loss']);
});

test('an open question counts once for both sides and a miss wipes the side', function () {
    $matchday = oddsMatchday(120);
    $question = fn (bool $answer) => ['id' => 7, 'text' => 'Q', 'answer' => $answer, 'status' => 'open'];
    // Obaj mają ten sam typ; jedyna różnica to odpowiedź na jedno pytanie ataku: zawsze trafia dokładnie jeden.
    $panel = ['tiebreak' => false, 'home' => oddsSide([1, 0], [], ['attack' => [$question(true)]]), 'away' => oddsSide([1, 0], [], ['attack' => [$question(false)]])];

    expect(LiveOdds::duel($matchday, $panel, [1, 0], 'full_time'))->toMatchArray(['win' => 50, 'draw' => 0, 'loss' => 50, 'open' => 1]);
});

test('a cup draw goes to the side with more experience', function () {
    $matchday = oddsMatchday(120);
    $home = oddsSide([1, 0]);
    $home['experience'] = 3.5;
    $panel = ['tiebreak' => true, 'home' => $home, 'away' => oddsSide([1, 0])];

    expect(LiveOdds::duel($matchday, $panel, [1, 0], 'full_time'))->toMatchArray(['win' => 100, 'draw' => 0, 'loss' => 0]);
});
