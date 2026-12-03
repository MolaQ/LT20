<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Models\LechMatch;
use App\Models\Matchday;
use Illuminate\Support\Facades\Cache;

/**
 * Szanse na zwycięstwo w pojedynku na żywo (03.12.2026, strona „Moja drużyna gra”, App\Support\LiveTeam).
 *
 * Przeglądamy wszystkie możliwe dalsze przebiegi i ważymy je prawdopodobieństwem:
 *  - bramki do końca meczu Lecha: rozkład Poissona z średniej Lecha i jego rywali w rozegranych kolejkach
 *    (z ostrożnym założeniem na start: 1,6 i 1,1 na mecz), przemnożonej przez pozostały czas gry (minuta z zegara od
 *    pierwszego gwizdka i etapu w protokole, plus doliczony czas i dogrywka, gdy jest zaznaczona),
 *  - kolejny gol Lecha: z szansą zależną od pozycji wystawieni zawodnicy na boisku (napastnik najczęściej, bramkarz
 *    prawie nigdy, rezerwowy tylko, jeśli jeszcze wejdzie) dają klubowi punkt za gola albo asystę,
 *  - gol rywala Lecha zabiera czyste konta,
 *  - pytanie bez rozstrzygnięcia: pół na pół; to samo pytanie liczy się raz dla obu stron (odpowiedzi mogą być różne),
 *  - remis w pucharze rozstrzyga doświadczenie wystawionych zawodników, a przy równym czas zapisu typu.
 * Gole i asysty już wpisane, trafione i spudłowane pytania oraz typ przy każdym wyniku są pewne.
 *
 * Każdy nowy stan (numer wersji kolejki) dopisujemy do historii pojedynku: z niej rysuje się wykres szans.
 */
final class LiveOdds
{
    /** Średnie na start (zanim sezon da własne): gole Lecha i rywala na mecz. */
    private const PRIOR_FOR = 1.6;

    private const PRIOR_AGAINST = 1.1;

    /** Waga założenia na start w meczach (im więcej rozegranych kolejek, tym mniej znaczy). */
    private const PRIOR_WEIGHT = 5;

    /**
     * Ile punktów (gol albo asysta) daje średnio zawodnik na boisku przy jednym golu Lecha, według pozycji.
     * Razem jedenastka daje ok. 1,7 punktu na gola (gol i zwykle asysta).
     */
    public const PER_GOAL = ['forward' => 0.29, 'midfielder' => 0.2, 'defender' => 0.08, 'goalkeeper' => 0.01];

    /** Rezerwowy (jeszcze nie grał): szansa, że wejdzie i zdąży, przed i po przerwie. */
    private const BENCH_FIRST = 0.3;

    private const BENCH_SECOND = 0.12;

    /** Najwięcej kolejnych goli każdej strony, które bierzemy pod uwagę. */
    private const MAX_EXTRA = 6;

    /** Jak długo trzymamy historię szans (wykres). */
    private const HISTORY_TTL = 14 * 86400;

    /**
     * Ile meczu zostało (w 90-minutowych meczach) i minuta teraz.
     *
     * @return array{rest: float, minute: int}
     */
    public static function clock(Matchday $matchday, string $phase): array
    {
        $elapsed = $matchday->kickoff_at ? max(0, $matchday->kickoff_at->diffInMinutes(now(), false)) : 0;
        $extra = $matchday->lechMatch instanceof LechMatch && $matchday->lechMatch->extra_time;
        // Minuta gry: przerwa ok. 15 minut, doliczony czas po 3 minuty na połowę.
        $minute = match ($phase) {
            'first_half' => min(45, (int) $elapsed),
            'half_time' => 45,
            'second_half' => (int) min(90, max(45, $elapsed - 18)),
            'extra_time' => (int) min(120, max(90, $elapsed - 23)),
            default => $extra ? 120 : 90,
        };
        if ($phase === 'full_time') {
            return ['rest' => 0.0, 'minute' => $minute];
        }
        $end = $extra ? 120 : 90;
        // Doliczony czas: w każdej połowie, która jeszcze trwa albo się nie zaczęła, po 3 minuty.
        $stoppage = ($minute < 45 ? 6 : ($minute < 90 ? 3 : 0)) + ($extra && $minute < 120 ? 2 : 0);

        return ['rest' => max(0.02, ($end - $minute + $stoppage) / 90), 'minute' => $minute];
    }

    /**
     * Średnie gole Lecha i jego rywali na mecz: rozegrane kolejki ważone z założeniem na start.
     *
     * @return array{0: float, 1: float}
     */
    public static function rates(): array
    {
        return Cache::remember('live.odds.rates', 3600, function () {
            $played = Matchday::where('status', MatchdayStatus::Played->value)->whereNotNull('lech_goals')->get(['lech_goals', 'opponent_goals']);
            $n = $played->count();

            return [
                ($played->sum('lech_goals') + self::PRIOR_FOR * self::PRIOR_WEIGHT) / ($n + self::PRIOR_WEIGHT),
                ($played->sum('opponent_goals') + self::PRIOR_AGAINST * self::PRIOR_WEIGHT) / ($n + self::PRIOR_WEIGHT),
            ];
        });
    }

    /**
     * Szansa, że przy kolejnym golu Lecha klub dostanie punkt (gol albo asysta wystawionego zawodnika).
     *
     * @param  list<array<string, mixed>>  $players  LiveTeam::players
     */
    public static function perGoal(array $players, int $minute): float
    {
        $sum = 0.0;
        foreach ($players as $p) {
            $share = self::PER_GOAL[(string) $p['position']] ?? 0.0;
            $sum += match ($p['status']) {
                'played' => $share,
                'bench' => $share * ($minute < 45 ? self::BENCH_FIRST : ($minute < 75 ? self::BENCH_SECOND : 0.0)),
                default => 0.0,
            };
        }

        return min(0.9, $sum);
    }

    /**
     * Szanse pojedynku dla strony po lewej: wygrana, remis, porażka (w procentach, razem 100) i opis założeń.
     *
     * @param  array<string, mixed>  $panel  LiveTeam (strony z numbers, players, questions, experience, tip_order)
     * @param  array{0: int, 1: int}  $score  wynik meczu Lecha teraz
     * @return array{win: int, draw: int, loss: int, rest_minutes: int, rates: array{0: float, 1: float}, per_goal: array{0: float, 1: float}, open: int}
     */
    public static function duel(Matchday $matchday, array $panel, array $score, string $phase): array
    {
        $clock = self::clock($matchday, $phase);
        $rates = self::rates();
        $home = $panel['home'];
        $away = $panel['away'];
        $virtual = (bool) ($away['virtual'] ?? false);

        // Kolejne gole Lecha i rywala: Poisson z ucięciem na MAX_EXTRA.
        $pLech = self::poisson($rates[0] * $clock['rest']);
        $pOpp = self::poisson($rates[1] * $clock['rest']);

        $h = self::sideModel($home, $clock['minute']);
        $a = $virtual ? null : self::sideModel($away, $clock['minute']);

        // Pytania bez rozstrzygnięcia z obu stron (to samo pytanie raz). Dalej liczy się tylko, ile każda strona ma z pytań,
        // więc rozstrzygnięcia o tym samym skutku sklejamy (mniej przebiegów do przejrzenia).
        $open = array_values(array_unique(array_merge($h['open'], $a['open'] ?? [])));
        $outcomes = 1 << count($open);
        $byBonus = [];
        for ($mask = 0; $mask < $outcomes; $mask++) {
            $truth = [];
            foreach ($open as $i => $id) {
                $truth[$id] = (bool) ($mask & (1 << $i));
            }
            $bonus = array_merge(self::questionPoints($h, $truth), $a ? self::questionPoints($a, $truth) : [0, 0]);
            $key = implode(',', $bonus);
            $byBonus[$key] = ['bonus' => $bonus, 'p' => ($byBonus[$key]['p'] ?? 0) + 1 / $outcomes];
        }

        $tiebreak = $a !== null && $panel['tiebreak'] ? self::tiebreak($home, $away) : null;
        $win = $draw = $loss = 0.0;
        foreach ($byBonus as ['bonus' => [$hqa, $hqd, $aqa, $aqd], 'p' => $pq]) {
            foreach ($pLech as $k => $pk) {
                foreach ($pOpp as $j => $pj) {
                    $p = $pq * $pk * $pj;
                    if ($p < 1e-9) {
                        continue;
                    }
                    $lech = $score[0] + $k;
                    $opp = $score[1] + $j;
                    $hTip = $h['tip'] ? Scoring::tip($h['tip'][0], $h['tip'][1], $lech, $opp)['points'] : 0;
                    $hClean = $j === 0 ? $h['clean'] : 0;
                    $hx = self::binomial($k, $h['per_goal']);

                    if ($a === null) {
                        // Wirtualny Lech: jego gole (i samobóje gracza) minus obrona gracza.
                        $theirs = Scoring::goals($lech + $h['own_goals'], $hClean + $hqd);
                        foreach ($hx as $x => $px) {
                            self::add($win, $draw, $loss, $hTip + $h['players'] + $x + $hqa, $theirs, $p * $px, null);
                        }

                        continue;
                    }

                    $aTip = $a['tip'] ? Scoring::tip($a['tip'][0], $a['tip'][1], $lech, $opp)['points'] : 0;
                    $aClean = $j === 0 ? $a['clean'] : 0;
                    $ax = self::binomial($k, $a['per_goal']);
                    foreach ($hx as $x => $px) {
                        foreach ($ax as $y => $py) {
                            $mine = Scoring::goals($hTip + $h['players'] + $x + $hqa + $a['own_goals'], $aClean + $aqd);
                            $theirs = Scoring::goals($aTip + $a['players'] + $y + $aqa + $h['own_goals'], $hClean + $hqd);
                            self::add($win, $draw, $loss, $mine, $theirs, $p * $px * $py, $tiebreak);
                        }
                    }
                }
            }
        }

        [$w, $d, $l] = self::percents([$win, $draw, $loss]);

        return [
            'win' => $w, 'draw' => $d, 'loss' => $l,
            'rest_minutes' => (int) round($clock['rest'] * 90),
            'rates' => $rates,
            'per_goal' => [$h['per_goal'], $a['per_goal'] ?? 0.0],
            'open' => count($open),
        ];
    }

    /**
     * Zapis stanu do historii pojedynku (raz na wersję kolejki i pięciominutowy odcinek zegara) i cała historia.
     *
     * @param  array{win: int, draw: int, loss: int}  $odds
     * @return list<array{at: int, win: int, draw: int, loss: int, label: string}>
     */
    public static function track(Matchday $matchday, string $key, array $odds, string $label): array
    {
        $cacheKey = 'live.odds.'.$matchday->id.'.'.$key;
        /** @var list<array{at: int, win: int, draw: int, loss: int, label: string, stamp?: string}> $history */
        $history = Cache::get($cacheKey, []);
        $stamp = LiveScore::version($matchday).'.'.intdiv(now()->getTimestamp(), 300);
        $last = $history === [] ? null : $history[count($history) - 1];
        if ($last === null || ($last['stamp'] ?? '') !== $stamp) {
            if ($last === null || $last['win'] !== $odds['win'] || $last['draw'] !== $odds['draw'] || $last['label'] !== $label) {
                $history[] = ['at' => now()->getTimestamp(), 'win' => $odds['win'], 'draw' => $odds['draw'], 'loss' => $odds['loss'], 'label' => $label, 'stamp' => $stamp];
                Cache::put($cacheKey, $history, self::HISTORY_TTL);
            }
        }

        return self::clean($history);
    }

    /**
     * Zapisana historia pojedynku (po meczu, bez dopisywania).
     *
     * @return list<array{at: int, win: int, draw: int, loss: int, label: string}>
     */
    public static function history(Matchday $matchday, string $key): array
    {
        /** @var list<array{at: int, win: int, draw: int, loss: int, label: string, stamp?: string}> $history */
        $history = Cache::get('live.odds.'.$matchday->id.'.'.$key, []);

        return self::clean($history);
    }

    /**
     * Historia bez znacznika wersji.
     *
     * @param  list<array{at: int, win: int, draw: int, loss: int, label: string, stamp?: string}>  $history
     * @return list<array{at: int, win: int, draw: int, loss: int, label: string}>
     */
    private static function clean(array $history): array
    {
        return array_map(fn (array $row) => ['at' => $row['at'], 'win' => $row['win'], 'draw' => $row['draw'], 'loss' => $row['loss'], 'label' => $row['label']], $history);
    }

    /**
     * Strona pojedynku jako liczby do symulacji.
     *
     * @param  array<string, mixed>  $side
     * @return array{tip: array{0: int, 1: int}|null, players: int, clean: int, own_goals: int, per_goal: float, open: list<int>, questions: array<string, list<array<string, mixed>>>}
     */
    private static function sideModel(array $side, int $minute): array
    {
        $players = $side['players'];
        $numbers = $side['numbers'] ?? [];
        $open = [];
        foreach (['attack', 'defense'] as $s) {
            foreach ($side['questions'][$s] as $q) {
                if ($q['status'] === 'open') {
                    $open[] = (int) $q['id'];
                }
            }
        }
        $tip = $numbers['tip_score'] ?? null;

        return [
            'tip' => is_array($tip) ? [(int) $tip[0], (int) $tip[1]] : null,
            'players' => (int) array_sum(array_column($players, 'attack')),
            'clean' => (int) array_sum(array_column($players, 'defense')),
            'own_goals' => (int) ($numbers['own_goals'] ?? 0),
            'per_goal' => self::perGoal($players, $minute),
            'open' => $open,
            'questions' => $side['questions'],
        ];
    }

    /**
     * Bonus z pytań strony przy danym rozstrzygnięciu otwartych pytań: pudło zeruje stronę.
     *
     * @param  array<string, mixed>  $model
     * @param  array<int, bool>  $truth
     * @return array{0: int, 1: int}
     */
    private static function questionPoints(array $model, array $truth): array
    {
        $out = [];
        foreach (['attack', 'defense'] as $s) {
            $hits = 0;
            $missed = false;
            foreach ($model['questions'][$s] as $q) {
                $status = $q['status'];
                if ($status === 'open') {
                    $status = $truth[(int) $q['id']] === (bool) $q['answer'] ? 'hit' : 'miss';
                }
                if ($status === 'hit') {
                    $hits++;
                } elseif ($status === 'miss') {
                    $missed = true;
                }
            }
            $out[] = $missed ? 0 : $hits;
        }

        return [$out[0], $out[1]];
    }

    /**
     * Remis w pucharze: true, gdy wygrywa strona po lewej (doświadczenie, potem czas typu).
     *
     * @param  array<string, mixed>  $home
     * @param  array<string, mixed>  $away
     */
    private static function tiebreak(array $home, array $away): bool
    {
        $he = round((float) $home['experience'], 1);
        $ae = round((float) $away['experience'], 1);

        return $he !== $ae ? $he > $ae : Scoring::homeWinsOnTime($home['tip_order'] ?? null, $away['tip_order'] ?? null);
    }

    private static function add(float &$win, float &$draw, float &$loss, int $mine, int $theirs, float $p, ?bool $tiebreak): void
    {
        if ($mine > $theirs || ($mine === $theirs && $tiebreak === true)) {
            $win += $p;
        } elseif ($mine < $theirs || ($mine === $theirs && $tiebreak === false)) {
            $loss += $p;
        } else {
            $draw += $p;
        }
    }

    /**
     * Rozkład Poissona 0..MAX_EXTRA (ostatnia wartość zbiera resztę).
     *
     * @return array<int, float>
     */
    private static function poisson(float $lambda): array
    {
        $out = [];
        $term = exp(-$lambda);
        $sum = 0.0;
        for ($k = 0; $k < self::MAX_EXTRA; $k++) {
            $out[$k] = $term;
            $sum += $term;
            $term *= $lambda / ($k + 1);
        }
        $out[self::MAX_EXTRA] = max(0.0, 1 - $sum);

        return $out;
    }

    /**
     * Rozkład dwumianowy: ile z $n goli Lecha da klubowi punkt.
     *
     * @return array<int, float>
     */
    private static function binomial(int $n, float $p): array
    {
        if ($n === 0 || $p <= 0) {
            return [0 => 1.0];
        }
        $out = [];
        $c = 1.0;
        for ($x = 0; $x <= $n; $x++) {
            $out[$x] = $c * ($p ** $x) * ((1 - $p) ** ($n - $x));
            $c = $c * ($n - $x) / ($x + 1);
        }

        return $out;
    }

    /**
     * Procenty całkowite, które sumują się do 100 (największe reszty dostają brakujące punkty).
     *
     * @param  array{0: float, 1: float, 2: float}  $values
     * @return array{0: int, 1: int, 2: int}
     */
    private static function percents(array $values): array
    {
        $total = array_sum($values) ?: 1.0;
        $raw = array_map(fn (float $v) => $v / $total * 100, $values);
        $out = array_map(fn (float $v) => (int) floor($v), $raw);
        $left = 100 - array_sum($out);
        $rest = $raw;
        foreach ($rest as $i => $v) {
            $rest[$i] = $v - $out[$i];
        }
        arsort($rest);
        foreach (array_keys($rest) as $i) {
            if ($left-- <= 0) {
                break;
            }
            $out[$i]++;
        }

        return [$out[0], $out[1], $out[2]];
    }
}
