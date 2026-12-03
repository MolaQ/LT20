<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Support\LiveOdds;

// Szanse na zwycięstwo w pojedynku na żywo: punkty szans każdej strony (typ, zawodnicy, pytania), a po końcowym
// gwizdku każda kombinacja czekających pytań.

function oddsMatchday(): Matchday
{
    $season = Season::firstOrCreate(['number' => 1], ['status' => SeasonStatus::Active->value]);

    return Matchday::create(['season_id' => $season->id, 'number' => Matchday::count() + 1, 'opponent' => 'Legia', 'is_home' => true,
        'kickoff_at' => now()->subHour(), 'status' => MatchdayStatus::Planned->value]);
}

/**
 * @param  list<array{0: int, 1: string, 2: string, 3?: int, 4?: int}>  $players  [id, pozycja, stan, gole, asysty]
 * @param  array{attack?: list<array<string, mixed>>, defense?: list<array<string, mixed>>}  $questions
 * @param  array{tip?: int, players?: int, clean?: int}  $now  liczby z LiveScore::side (po gwizdku)
 * @return array<string, mixed>
 */
function oddsSide(?array $tip, array $players = [], array $questions = [], array $now = []): array
{
    $range = fn (int $v) => ['now' => $v, 'min' => $v, 'max' => $v];

    return [
        'name' => 'X',
        'numbers' => ['tip_score' => $tip, 'own_goals' => 0, 'tip' => $range($now['tip'] ?? 0), 'players' => $range($now['players'] ?? 0), 'clean' => $range($now['clean'] ?? 0)],
        'players' => array_map(fn ($p) => ['id' => $p[0], 'position' => $p[1], 'status' => $p[2], 'goals' => $p[3] ?? 0, 'assists' => $p[4] ?? 0, 'own_goals' => 0], $players),
        'questions' => ['attack' => $questions['attack'] ?? [], 'defense' => $questions['defense'] ?? []],
        'experience' => 0.0,
        'tip_order' => null,
    ];
}

/** @return array<string, mixed> */
function oddsQuestion(int $id, string $status, bool $answer = true): array
{
    return ['id' => $id, 'text' => 'Q'.$id, 'answer' => $answer, 'status' => $status];
}

test('the tip is worth its points now plus what the next goal would add', function () {
    // Tabela MolaQ dla typu 2:0 i wcześniejszy przykład dla typu 3:2.
    $two = ['0:0' => 0.5, '1:0' => 2.0, '2:0' => 3.0, '2:1' => 2.0, '3:2' => 2.0, '0:1' => 0.0, '1:1' => 0.5, '2:2' => 0.5];
    foreach ($two as $score => $value) {
        expect(LiveOdds::tipValue([2, 0], array_map('intval', explode(':', $score))))->toBe($value);
    }
    $three = ['0:1' => 0.0, '1:1' => 1.0, '2:1' => 2.0, '2:2' => 1.0];
    foreach ($three as $score => $value) {
        expect(LiveOdds::tipValue([3, 2], array_map('intval', explode(':', $score))))->toBe($value);
    }
    expect(LiveOdds::tipValue([3, 2], [2, 3], true))->toBe(0.0);
});

test('the tip outlook tells what is certain, possible and gone', function () {
    $outlook = LiveOdds::tipOutlook([2, 0], [2, 1], false);

    expect($outlook['now'])->toBe(1)->and($outlook['max'])->toBe(2)
        ->and($outlook['parts'])->toBe(['outcome' => 'now', 'diff' => 'possible', 'exact' => 'lost']);
});

test('chance points: forwards weigh more than defenders and the ratio gives the chance', function () {
    $panel = ['tiebreak' => false, 'fixture' => [],
        'home' => oddsSide([1, 1], [[1, 'forward', 'played'], [2, 'forward', 'played']]),
        'away' => oddsSide([1, 1], [[3, 'defender', 'bench'], [4, 'defender', 'absent']])];

    // Typ 1:1 przy 0:0 = 2 dla obu. Lewa: 2 + 1,5 + 1,5 = 5, prawa: 2 + 0,5 = 2,5, czyli 5 / 7,5 = 67%.
    expect(LiveOdds::duel(oddsMatchday(), $panel, [0, 0], 'first_half'))->toMatchArray(['win' => 67, 'loss' => 33, 'mode' => 'points', 'points' => [5.0, 2.5]]);
});

test('a player fielded by both teams counts for neither and clean sheets end with the first goal conceded', function () {
    $home = oddsSide(null, [[1, 'defender', 'played'], [9, 'forward', 'played', 1]]);
    $away = oddsSide(null, [[9, 'forward', 'played', 1], [5, 'goalkeeper', 'played']]);
    $panel = ['tiebreak' => false, 'fixture' => [], 'home' => $home, 'away' => $away];

    // Bez straconego gola: obrońca 1 + czyste konto 1 = 2, bramkarz tak samo; wspólny napastnik nie liczy się nikomu.
    expect(LiveOdds::duel(oddsMatchday(), $panel, [1, 0], 'second_half')['points'])->toBe([2.0, 2.0])
        ->and(LiveOdds::duel(oddsMatchday(), $panel, [1, 1], 'second_half')['points'])->toBe([1.0, 1.0]);
});

test('a miss wipes the questions of its side but the players still count', function () {
    $questions = ['attack' => [oddsQuestion(1, 'hit'), oddsQuestion(2, 'open'), oddsQuestion(3, 'open')]];
    $missed = ['attack' => [oddsQuestion(1, 'hit'), oddsQuestion(2, 'miss'), oddsQuestion(3, 'open')]];
    $panel = fn (array $q) => ['tiebreak' => false, 'fixture' => [], 'home' => oddsSide(null, [[1, 'forward', 'played', 1]], $q), 'away' => oddsSide(null)];

    // Jedno trafione i dwa czekające: 2; pudło zeruje pytania, zostaje napastnik 1,5 + gol 1.
    expect(LiveOdds::duel(oddsMatchday(), $panel($questions), [1, 0], 'second_half')['points'][0])->toBe(4.5)
        ->and(LiveOdds::duel(oddsMatchday(), $panel($missed), [1, 0], 'second_half')['points'][0])->toBe(2.5);
});

test('after the final whistle every combination of the waiting questions decides', function () {
    $q = fn (bool $answer) => oddsQuestion(7, 'open', $answer);
    // Ten sam typ i atak; jedyna różnica to odpowiedź na jedno pytanie ataku: zawsze trafia dokładnie jeden.
    $panel = ['tiebreak' => false, 'fixture' => [],
        'home' => oddsSide([1, 0], [], ['attack' => [$q(true)]], ['tip' => 3]),
        'away' => oddsSide([1, 0], [], ['attack' => [$q(false)]], ['tip' => 3])];

    expect(LiveOdds::duel(oddsMatchday(), $panel, [1, 0], 'full_time'))->toMatchArray(['win' => 50, 'draw' => 0, 'loss' => 50, 'mode' => 'questions', 'open' => 1]);

    // Gdy przewagi nie odrobi żadna odpowiedź: od razu 100.
    $panel['home']['numbers']['players'] = ['now' => 3, 'min' => 3, 'max' => 3];
    expect(LiveOdds::duel(oddsMatchday(), $panel, [1, 0], 'full_time'))->toMatchArray(['win' => 100, 'loss' => 0]);
});

test('a decided duel is certain and a cup draw goes to more experience', function () {
    $decided = ['tiebreak' => false, 'fixture' => ['decided' => true, 'home' => ['now' => 2], 'away' => ['now' => 1]], 'home' => oddsSide(null), 'away' => oddsSide(null)];
    expect(LiveOdds::duel(oddsMatchday(), $decided, [2, 1], 'second_half'))->toMatchArray(['win' => 100, 'mode' => 'decided']);

    $home = oddsSide([1, 0], [], [], ['tip' => 3]);
    $home['experience'] = 3.5;
    $cup = ['tiebreak' => true, 'fixture' => [], 'home' => $home, 'away' => oddsSide([1, 0], [], [], ['tip' => 3])];
    expect(LiveOdds::duel(oddsMatchday(), $cup, [1, 0], 'full_time'))->toMatchArray(['win' => 100, 'draw' => 0, 'loss' => 0]);
});
