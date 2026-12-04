<?php

namespace App\Support;

use App\Models\Matchday;
use Illuminate\Support\Facades\Cache;

/**
 * Szanse na zwycięstwo w pojedynku na żywo (03.12.2026, wzór ustalony z MolaQ na symulacji w wątku „Moja drużyna gra”).
 *
 * Każda strona zbiera punkty szans, a szansa = moje punkty / (moje + rywala):
 *  - typ: punkty przy obecnym wyniku plus to, co dałby następny gol (najwyżej 1); gdy rozstrzygnięcie jeszcze się nie
 *    zgadza, połowa tego (też najwyżej 1). Typ 2:0: przy 0:0 0,5, przy 1:0 2, przy 2:0 3, przy 1:1 0,5, przy 0:1 0,
 *  - zawodnik na boisku: napastnik 1,5, pomocnik 1,25, obrońca i bramkarz 1; na ławce 0,5; kadra Lecha jeszcze
 *    nieznana 0,75; poza kadrą meczową albo odpoczywa 0. Każdy gol i asysta +1. Bramkarz i obrońca na boisku +1 za
 *    czyste konto, dopóki Lech nie stracił gola. Samobój zawodnika +1 dla rywala,
 *  - zawodnik wystawiony przez obie strony nie liczy się żadnej z nich,
 *  - pytanie trafione 1, czekające 0,5, unieważnione 0; pudło zeruje pytania swojej strony (jak w rozliczeniu:
 *    zawodnicy liczą się dalej),
 *  - w rundzie pucharowej +1 dla strony z większym doświadczeniem wystawionych zawodników (w klubie, z tym meczem).
 * Gdy wynik pojedynku już się nie zmieni: 100 albo 0. Po końcowym gwizdku, gdy czekają jeszcze pytania, sprawdzamy każdą
 * kombinację odpowiedzi (każda pół na pół) i rozliczamy pojedynek według zasad gry.
 *
 * Każdy nowy stan (numer wersji kolejki) dopisujemy do historii pojedynku: z niej rysuje się wykres szans.
 */
final class LiveOdds
{
    /** Zawodnik na boisku według pozycji. */
    public const ON_PITCH = ['forward' => 1.5, 'midfielder' => 1.25, 'defender' => 1.0, 'goalkeeper' => 1.0];

    public const BENCH = 0.5;

    /** Kadra meczowa Lecha jeszcze nieznana. */
    public const UNKNOWN = 0.75;

    public const QUESTION_OPEN = 0.5;

    /** Najwięcej czekających pytań, których kombinacje przeglądamy po końcowym gwizdku. */
    private const MAX_OPEN = 12;

    /** Jak długo trzymamy historię szans (wykres). */
    private const HISTORY_TTL = 14 * 86400;

    /**
     * Szanse pojedynku dla strony po lewej: wygrana, remis, porażka (w procentach, razem 100).
     * Tryb: points (punkty szans), questions (po gwizdku, kombinacje czekających pytań), decided (wynik przesądzony).
     *
     * @param  array<string, mixed>  $panel  LiveTeam (fixture, strony z numbers, players, questions, experience, tip_order)
     * @param  array{0: int, 1: int}  $score  wynik meczu Lecha teraz
     * @return array{win: int, draw: int, loss: int, mode: string, open: int, points: array{0: float, 1: float}}
     */
    public static function duel(Matchday $matchday, array $panel, array $score, string $phase): array
    {
        /** @var array<string, mixed> $home */
        $home = $panel['home'];
        /** @var array<string, mixed> $away */
        $away = $panel['away'];
        $virtual = (bool) ($away['virtual'] ?? false);
        $final = $phase === 'full_time';
        $tiebreak = (bool) ($panel['tiebreak'] ?? false);

        $points = [
            self::points($home, $virtual ? [] : $away, $score, $final, $tiebreak),
            $virtual ? self::virtualPoints($home, $score, $final) : self::points($away, $home, $score, $final, $tiebreak),
        ];
        // To samo pytanie liczymy raz, nawet gdy czeka u obu stron.
        $open = count(self::openQuestions($home) + ($virtual ? [] : self::openQuestions($away)));

        // Wynik pojedynku, którego nic już nie zmieni.
        /** @var array<string, mixed> $fx */
        $fx = $panel['fixture'] ?? [];
        if (($fx['decided'] ?? false) && isset($fx['home']['now'], $fx['away']['now'])) {
            $winner = is_string($fx['winner'] ?? null) ? $fx['winner'] : null;
            $result = self::result((int) $fx['home']['now'], (int) $fx['away']['now'], $winner, $tiebreak && ! $virtual ? self::tiebreak($home, $away) : null);

            return $result + ['mode' => 'decided', 'open' => 0, 'points' => $points];
        }

        // Po końcowym gwizdku znamy wszystko poza czekającymi pytaniami: każda kombinacja odpowiedzi pół na pół.
        if ($final && ! $virtual && $open <= self::MAX_OPEN) {
            [$w, $d, $l] = self::percents(self::settleQuestions($home, $away, $tiebreak));

            return ['win' => $w, 'draw' => $d, 'loss' => $l, 'mode' => 'questions', 'open' => $open, 'points' => $points];
        }

        $sum = $points[0] + $points[1];
        $win = $sum > 0 ? (int) round($points[0] / $sum * 100) : 50;

        return ['win' => $win, 'draw' => 0, 'loss' => 100 - $win, 'mode' => 'points', 'open' => $open, 'points' => $points];
    }

    /**
     * Wartość typu teraz: punkty przy obecnym wyniku plus to, co dałby następny gol (najwyżej 1, połowa, gdy
     * rozstrzygnięcie jeszcze się nie zgadza). Po końcowym gwizdku same punkty.
     *
     * @param  array{0: int, 1: int}  $tip
     * @param  array{0: int, 1: int}  $score
     */
    public static function tipValue(array $tip, array $score, bool $final = false): float
    {
        $now = Scoring::tip($tip[0], $tip[1], $score[0], $score[1])['points'];
        if ($final) {
            return (float) $now;
        }
        $next = max(Scoring::tip($tip[0], $tip[1], $score[0] + 1, $score[1])['points'], Scoring::tip($tip[0], $tip[1], $score[0], $score[1] + 1)['points']);
        $gain = max(0, $next - $now);
        $outcome = ($tip[0] <=> $tip[1]) === ($score[0] <=> $score[1]);

        return $now + min($outcome ? (float) $gain : $gain / 2, 1.0);
    }

    /**
     * Typ przy obecnym wyniku: punkty teraz, najwięcej możliwych do końca meczu i stan każdego składnika
     * (sure: pewne po meczu, now: jest teraz, ale wynik może się zmienić, possible: jeszcze możliwe, lost: już nie).
     *
     * @param  array{0: int, 1: int}  $tip
     * @param  array{0: int, 1: int}  $score
     * @return array{now: int, max: int, parts: array{outcome: string, diff: string, exact: string}}
     */
    public static function tipOutlook(array $tip, array $score, bool $final): array
    {
        $now = Scoring::tip($tip[0], $tip[1], $score[0], $score[1]);
        $reach = ['outcome' => false, 'diff' => false, 'exact' => false];
        $max = $now['points'];
        // Gole tylko przybywają: sprawdzamy wyniki końcowe nie mniejsze niż teraz.
        for ($l = $score[0]; ! $final && $l <= max($score[0], $tip[0]) + 3; $l++) {
            for ($o = $score[1]; $o <= max($score[1], $tip[1]) + 3; $o++) {
                $t = Scoring::tip($tip[0], $tip[1], $l, $o);
                $max = max($max, $t['points']);
                foreach ($reach as $k => $v) {
                    $reach[$k] = $v || $t[$k];
                }
            }
        }
        $parts = [];
        foreach (['outcome', 'diff', 'exact'] as $k) {
            $parts[$k] = match (true) {
                $now[$k] => $final ? 'sure' : 'now',
                $reach[$k] => 'possible',
                default => 'lost',
            };
        }

        return ['now' => $now['points'], 'max' => $max, 'parts' => $parts];
    }

    /**
     * Punkty szans jednej strony.
     *
     * @param  array<string, mixed>  $side
     * @param  array<string, mixed>  $other  rywal (wspólni zawodnicy nie liczą się nikomu); pusty przy wirtualnym rywalu
     * @param  array{0: int, 1: int}  $score
     */
    public static function points(array $side, array $other, array $score, bool $final, bool $tiebreak): float
    {
        $tip = $side['numbers']['tip_score'] ?? null;
        $total = is_array($tip) ? self::tipValue([(int) $tip[0], (int) $tip[1]], $score, $final) : 0.0;

        foreach (['attack', 'defense'] as $s) {
            $sum = 0.0;
            $missed = false;
            foreach ($side['questions'][$s] ?? [] as $q) {
                $sum += match ($q['status']) {
                    'hit' => 1.0,
                    'open' => self::QUESTION_OPEN,
                    default => 0.0,
                };
                $missed = $missed || $q['status'] === 'miss';
            }
            $total += $missed ? 0.0 : $sum;
        }

        $mine = self::playerIds($side);
        $theirs = self::playerIds($other);
        foreach ($side['players'] ?? [] as $p) {
            if (! isset($theirs[(int) ($p['id'] ?? 0)])) {
                $total += self::presence($p) + (int) ($p['goals'] ?? 0) + (int) ($p['assists'] ?? 0) + self::cleanChance($p, $score);
            }
        }
        // Samobóje zawodników rywala to gole dla tej strony.
        foreach ($other['players'] ?? [] as $p) {
            if (! isset($mine[(int) ($p['id'] ?? 0)])) {
                $total += (int) ($p['own_goals'] ?? 0);
            }
        }
        if ($tiebreak && $other !== [] && round((float) ($side['experience'] ?? 0), 1) > round((float) ($other['experience'] ?? 0), 1)) {
            $total += 1;
        }

        return $total;
    }

    /**
     * Obecność zawodnika: szansa na gola albo asystę według pozycji i miejsca w meczu.
     *
     * @param  array<string, mixed>  $p
     */
    public static function presence(array $p): float
    {
        return match ($p['status'] ?? '') {
            'played' => self::ON_PITCH[(string) ($p['position'] ?? '')] ?? 1.0,
            'bench' => self::BENCH,
            'unknown' => self::UNKNOWN,
            default => 0.0,
        };
    }

    /**
     * Czyste konto jeszcze możliwe: bramkarz albo obrońca na boisku (albo przed wpisaniem kadry), Lech bez straconego gola.
     *
     * @param  array<string, mixed>  $p
     * @param  array{0: int, 1: int}  $score
     */
    public static function cleanChance(array $p, array $score): float
    {
        if ($score[1] > 0 || ! in_array($p['position'] ?? '', ['goalkeeper', 'defender'], true)) {
            return 0.0;
        }

        return match ($p['status'] ?? '') {
            'played' => 1.0,
            'unknown' => self::UNKNOWN,
            default => 0.0,
        };
    }

    /**
     * Id wystawionych zawodników strony (do wykrycia wspólnych).
     *
     * @param  array<string, mixed>  $side
     * @return array<int, true>
     */
    private static function playerIds(array $side): array
    {
        $out = [];
        foreach ($side['players'] ?? [] as $p) {
            if (isset($p['id'])) {
                $out[(int) $p['id']] = true;
            }
        }

        return $out;
    }

    /**
     * Wirtualny Lech Poznań (liga z nieparzystą liczbą zespołów): gole Lecha i samobóje zawodników gracza, a do końca
     * meczu jeszcze jeden możliwy gol.
     *
     * @param  array<string, mixed>  $home
     * @param  array{0: int, 1: int}  $score
     */
    private static function virtualPoints(array $home, array $score, bool $final): float
    {
        return $score[0] + (int) ($home['numbers']['own_goals'] ?? 0) + ($final ? 0 : 1);
    }

    /**
     * Czekające pytania strony (id => true).
     *
     * @param  array<string, mixed>  $side
     * @return array<int, true>
     */
    private static function openQuestions(array $side): array
    {
        $out = [];
        foreach (['attack', 'defense'] as $s) {
            foreach ($side['questions'][$s] ?? [] as $q) {
                if ($q['status'] === 'open') {
                    $out[(int) $q['id']] = true;
                }
            }
        }

        return $out;
    }

    /**
     * Rozliczenie po końcowym gwizdku przy każdej kombinacji czekających pytań: wygrana, remis, porażka (ułamki).
     * To samo pytanie liczy się raz dla obu stron (odpowiedzi mogą być różne).
     *
     * @param  array<string, mixed>  $home
     * @param  array<string, mixed>  $away
     * @return array{0: float, 1: float, 2: float}
     */
    private static function settleQuestions(array $home, array $away, bool $tiebreak): array
    {
        $ids = [];
        foreach ([$home, $away] as $side) {
            foreach (['attack', 'defense'] as $s) {
                foreach ($side['questions'][$s] ?? [] as $q) {
                    if ($q['status'] === 'open') {
                        $ids[(int) $q['id']] = true;
                    }
                }
            }
        }
        $ids = array_keys($ids);
        $n = 1 << count($ids);
        $hn = is_array($home['numbers'] ?? null) ? $home['numbers'] : [];
        $an = is_array($away['numbers'] ?? null) ? $away['numbers'] : [];
        $winner = $tiebreak ? self::tiebreak($home, $away) : null;
        $out = [0.0, 0.0, 0.0];
        for ($mask = 0; $mask < $n; $mask++) {
            $truth = [];
            foreach ($ids as $i => $id) {
                $truth[$id] = (bool) ($mask & (1 << $i));
            }
            [$ha, $hd] = self::questionPoints($home, $truth);
            [$aa, $ad] = self::questionPoints($away, $truth);
            $mine = Scoring::goals(self::sure($hn, 'tip') + self::sure($hn, 'players') + $ha + (int) ($an['own_goals'] ?? 0), self::sure($an, 'clean') + $ad);
            $theirs = Scoring::goals(self::sure($an, 'tip') + self::sure($an, 'players') + $aa + (int) ($hn['own_goals'] ?? 0), self::sure($hn, 'clean') + $hd);
            $r = self::result($mine, $theirs, null, $winner);
            $out[0] += $r['win'] / 100 / $n;
            $out[1] += $r['draw'] / 100 / $n;
            $out[2] += $r['loss'] / 100 / $n;
        }

        return $out;
    }

    /**
     * Liczba z LiveScore::side (typ, gole i asysty, czyste konta) w tej chwili.
     *
     * @param  array<string, mixed>  $numbers
     */
    private static function sure(array $numbers, string $key): int
    {
        $v = $numbers[$key] ?? null;

        return is_array($v) ? (int) ($v['now'] ?? 0) : 0;
    }

    /**
     * Wynik pojedynku jako 100 / 0: wygrana, remis albo porażka strony po lewej.
     *
     * @return array{win: int, draw: int, loss: int}
     */
    private static function result(int $mine, int $theirs, ?string $winner, ?bool $tiebreak): array
    {
        $win = match (true) {
            $winner === 'home' => true,
            $winner === 'away' => false,
            $mine !== $theirs => $mine > $theirs,
            default => $tiebreak,
        };

        return match ($win) {
            true => ['win' => 100, 'draw' => 0, 'loss' => 0],
            false => ['win' => 0, 'draw' => 0, 'loss' => 100],
            null => ['win' => 0, 'draw' => 100, 'loss' => 0],
        };
    }

    /**
     * Zapis stanu do historii pojedynku (raz na wersję kolejki i pięciominutowy odcinek zegara) i cała historia.
     * Nowy punkt, gdy zmieniły się szanse, opis albo stan pojedynku ($state: gole, typ, zawodnicy, pytania). Opis punktu
     * z $describe (co się zmieniło od poprzedniego punktu), a bez zmiany do opisania: $label.
     *
     * @param  array{win: int, draw: int, loss: int}  $odds
     * @param  array<string, mixed>  $state
     * @param  (callable(array<string, mixed>, array<string, mixed>): ?string)|null  $describe
     * @return list<array{at: int, win: int, draw: int, loss: int, label: string}>
     */
    public static function track(Matchday $matchday, string $key, array $odds, string $label, array $state = [], ?callable $describe = null): array
    {
        $cacheKey = 'live.odds.'.$matchday->id.'.'.$key;
        /** @var list<array{at: int, win: int, draw: int, loss: int, label: string, stamp?: string, state?: array<string, mixed>}> $history */
        $history = Cache::get($cacheKey, []);
        $stamp = LiveScore::version($matchday).'.'.intdiv(now()->getTimestamp(), 300);
        $last = $history === [] ? null : $history[count($history) - 1];
        if ($last === null || ($last['stamp'] ?? '') !== $stamp) {
            $changed = $last !== null && ($last['state'] ?? []) !== $state;
            if ($last !== null && $changed && $describe !== null && isset($last['state'])) {
                $label = $describe($last['state'], $state) ?? $label;
            }
            if ($last === null || $changed || $last['win'] !== $odds['win'] || $last['draw'] !== $odds['draw'] || $last['label'] !== $label) {
                $history[] = ['at' => now()->getTimestamp(), 'win' => $odds['win'], 'draw' => $odds['draw'], 'loss' => $odds['loss'], 'label' => $label, 'stamp' => $stamp, 'state' => $state];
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
     * @param  list<array{at: int, win: int, draw: int, loss: int, label: string, stamp?: string, state?: array<string, mixed>}>  $history
     * @return list<array{at: int, win: int, draw: int, loss: int, label: string}>
     */
    private static function clean(array $history): array
    {
        return array_map(fn (array $row) => ['at' => $row['at'], 'win' => $row['win'], 'draw' => $row['draw'], 'loss' => $row['loss'], 'label' => $row['label']], $history);
    }

    /**
     * Bonus z pytań strony przy danym rozstrzygnięciu otwartych pytań: pudło zeruje stronę.
     *
     * @param  array<string, mixed>  $side
     * @param  array<int, bool>  $truth
     * @return array{0: int, 1: int}
     */
    private static function questionPoints(array $side, array $truth): array
    {
        $out = [];
        foreach (['attack', 'defense'] as $s) {
            $hits = 0;
            $missed = false;
            foreach ($side['questions'][$s] ?? [] as $q) {
                $status = $q['status'];
                if ($status === 'open') {
                    $status = ($truth[(int) $q['id']] ?? false) === (bool) $q['answer'] ? 'hit' : 'miss';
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
        $he = round((float) ($home['experience'] ?? 0), 1);
        $ae = round((float) ($away['experience'] ?? 0), 1);

        return $he !== $ae ? $he > $ae : Scoring::homeWinsOnTime($home['tip_order'] ?? null, $away['tip_order'] ?? null);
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
