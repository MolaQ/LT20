<?php

namespace App\Support;

/**
 * Grafiki serii wpisów po kolejce (App\Support\SocialRecap, 03.12.2026), rysowane na serwerze w formacie 1080×1350
 * (pion 4:5: Facebook i Instagram). Dwa układy w stylu grafik kampanii (OgImage):
 *  - list(): tytuł, podtytuł i wiersze (nazwa, opis, wartość); długą listę dzieli się na kilka grafik po równo,
 *  - hero(): jedna duża wartość (wynik, liczba, nazwisko) i kilka linijek pod nią.
 * Na górze logo i numer kolejki, na dole przycisk lechtyper.pl i hashtag.
 */
final class RecapImage
{
    public const WIDTH = 1080;

    public const HEIGHT = 1350;

    /** Najwięcej wierszy na jednej grafice listy. */
    public const ROWS = 8;

    private const GOLD = '#fbbf24';

    private const SKY = '#93c5fd';

    /**
     * Lista podzielona po równo na grafiki (np. 11 wierszy: 6 + 5). Pusta lista: brak grafik.
     *
     * @param  list<array{0: string, 1?: string, 2?: string}>  $rows  [nazwa, opis pod nazwą, wartość po prawej]
     * @return list<string> PNG-i
     */
    public static function lists(string $eyebrow, string $title, string $subtitle, array $rows): array
    {
        $chunks = self::split($rows, self::ROWS);
        $pages = count($chunks);
        $out = [];
        foreach ($chunks as $i => $chunk) {
            $out[] = self::list($eyebrow, $title, $subtitle, $chunk, $pages > 1 ? ($i + 1).'/'.$pages : '');
        }

        return $out;
    }

    /**
     * Podział na możliwie równe części, każda najwyżej po $max (11 przy 8: 6 + 5, a nie 8 + 3).
     *
     * @template T
     *
     * @param  list<T>  $items
     * @return list<list<T>>
     */
    public static function split(array $items, int $max): array
    {
        if ($items === []) {
            return [];
        }
        $parts = (int) ceil(count($items) / max(1, $max));
        $size = max(1, (int) ceil(count($items) / $parts));

        return array_map('array_values', array_chunk($items, $size));
    }

    /** @param  list<array{0: string, 1?: string, 2?: string}>  $rows */
    public static function list(string $eyebrow, string $title, string $subtitle, array $rows, string $page = ''): string
    {
        $g = self::frame($eyebrow, $page);
        $y = 330;
        $y = self::heading($g, $y, $title, $subtitle);

        // Wiersze w półprzezroczystej karcie; wysokość dopasowana do liczby wierszy.
        $rowH = 96;
        $top = $y + 30;
        $g->rect(64, $top, 952, count($rows) * $rowH + 24, 28, '#0b1020', 0.55);
        foreach ($rows as $i => $row) {
            $rowTop = $top + 12 + $i * $rowH;
            if ($i % 2 === 1) {
                $g->rect(76, $rowTop, 928, $rowH, 16, '#ffffff', 0.05);
            }
            $value = (string) ($row[2] ?? '');
            $valueW = $value === '' ? 0 : $g->measure($value, 34, 'Black') + 24;
            $sub = (string) ($row[1] ?? '');
            $base = $sub === '' ? $rowTop + 60 : $rowTop + 46;
            $g->text(104, $base, $row[0], 34, '#ffffff', 'Bold', maxWidth: 880 - $valueW);
            if ($sub !== '') {
                $g->text(104, $rowTop + 80, $sub, 22, '#cbd5e1', 'SemiBold', maxWidth: 880 - $valueW);
            }
            if ($value !== '') {
                $g->text(984, $rowTop + 60, $value, 34, self::GOLD, 'Black', 'right');
            }
        }

        return $g->png();
    }

    /**
     * Wyniki pucharu para po parze (15.12.2026): zwycięzca jasny, przegrany przygaszony (bez pogrubiania), a awans po
     * „karnych” to złota ikonka „K” przy wyniku z legendą na dole karty. Długą listę dzieli się na kilka grafik po równo jak w lists().
     *
     * @param  list<array{home: string, away: string, score: string, winner: ?string, penalties: bool}>  $rows
     * @return list<string> PNG-i
     */
    public static function pairLists(string $eyebrow, string $title, string $subtitle, array $rows): array
    {
        $chunks = self::split($rows, self::ROWS);
        $pages = count($chunks);
        $out = [];
        foreach ($chunks as $i => $chunk) {
            $out[] = self::pairs($eyebrow, $title, $subtitle, $chunk, $pages > 1 ? ($i + 1).'/'.$pages : '');
        }

        return $out;
    }

    /** @param  list<array{home: string, away: string, score: string, winner: ?string, penalties: bool}>  $rows */
    public static function pairs(string $eyebrow, string $title, string $subtitle, array $rows, string $page = ''): string
    {
        $g = self::frame($eyebrow, $page);
        $y = self::heading($g, 330, $title, $subtitle);

        // Legenda ikonki karnych na dole karty tylko wtedy, gdy na tej grafice są karne (wiersze trochę niższe, żeby się zmieściła).
        $legend = in_array(true, array_column($rows, 'penalties'), true);
        $rowH = $legend ? 88 : 96;
        $top = $y + 30;
        $g->rect(64, $top, 952, count($rows) * $rowH + 24 + ($legend ? 48 : 0), 28, '#0b1020', 0.55);
        foreach ($rows as $i => $row) {
            $rowTop = $top + 12 + $i * $rowH;
            if ($i % 2 === 1) {
                $g->rect(76, $rowTop, 928, $rowH, 16, '#ffffff', 0.05);
            }
            $base = $rowTop + intdiv($rowH, 2) + 12;
            $scoreW = $g->measure($row['score'], 34, 'Black');
            $valueW = $scoreW + 24 + ($row['penalties'] ? 46 : 0);
            $sep = ' – ';
            $sepW = $g->measure($sep, 34, 'Bold');
            $room = 880 - $valueW - $sepW;
            $opacity = fn (string $side): float => $row['winner'] === null || $row['winner'] === $side ? 1.0 : 0.5;
            $homeW = $g->measure($row['home'], 34, 'Bold');
            $awayW = $g->measure($row['away'], 34, 'Bold');
            // Gdy obie nazwy się nie mieszczą, każda dostaje połowę miejsca (krótsza oddaje resztę dłuższej).
            $half = intdiv($room, 2);
            $homeMax = $homeW + $awayW <= $room ? $homeW : ($awayW < $half ? $room - $awayW : ($homeW < $half ? $homeW : $half));
            $x = 104;
            $x += $g->text($x, $base, $row['home'], 34, '#ffffff', 'Bold', maxWidth: max(40, $homeMax), opacity: $opacity('home'));
            $x += $g->text($x, $base, $sep, 34, '#ffffff', 'Bold', opacity: 0.6);
            $g->text($x, $base, $row['away'], 34, '#ffffff', 'Bold', maxWidth: max(40, 104 + 880 - $valueW - $x), opacity: $opacity('away'));
            if ($row['penalties']) {
                self::penaltyMark($g, 984 - $scoreW - 30, $base - 12);
            }
            $g->text(984, $base, $row['score'], 34, self::GOLD, 'Black', 'right');
        }
        if ($legend) {
            $legendY = $top + 12 + count($rows) * $rowH + 30;
            self::penaltyMark($g, 121, $legendY - 8, 14);
            $g->text(148, $legendY, __('Through on penalties: more experience, if equal the earlier tip'), 22, '#cbd5e1', 'SemiBold', maxWidth: 850);
        }

        return $g->png();
    }

    /** Złote kółko z literą „K”: awans po karnych (doświadczenie, potem czas typu). */
    private static function penaltyMark(Graphic $g, int $cx, int $cy, int $r = 17): void
    {
        $g->ellipse($cx, $cy, $r, $r, self::GOLD);
        $g->text($cx, $cy + intdiv($r * 6, 10), __('P'), (int) round($r * 1.2), '#0b1f4d', 'Black', 'center');
    }

    /**
     * Jedna duża wartość i linijki pod nią.
     *
     * @param  list<string>  $lines
     */
    public static function hero(string $eyebrow, string $title, string $big, array $lines): string
    {
        $g = self::frame($eyebrow);
        $y = self::heading($g, 360, $title, '');

        $size = $g->fitSize($big, 200, 'Black', 900, 60);
        $y += 60 + (int) round($size * 0.9);
        $g->text(540, $y, $big, $size, '#ffffff', 'Black', 'center');

        $y += 110;
        foreach ($lines as $line) {
            foreach (self::wrap($g, $line, 34, 'SemiBold', 900) as $part) {
                $g->text(540, $y, $part, 34, '#dbeafe', 'SemiBold', 'center');
                $y += 50;
            }
            $y += 18;
        }

        return $g->png();
    }

    /**
     * Pytania zestawu z poprawną odpowiedzią i odsetkiem trafień (tekst pytania w dwóch linijkach).
     *
     * @param  list<array{text: string, yes: ?int, answers: int, correct: ?bool}>  $questions
     */
    public static function answers(string $eyebrow, string $title, string $subtitle, array $questions): string
    {
        $g = self::frame($eyebrow);
        $y = self::heading($g, 330, $title, $subtitle);
        $top = $y + 30;
        $rowH = 150;
        $g->rect(64, $top, 952, count($questions) * $rowH + 24, 28, '#0b1020', 0.55);
        foreach ($questions as $i => $q) {
            $rowTop = $top + 12 + $i * $rowH;
            $lines = array_slice(self::wrap($g, $q['text'], 28, 'Bold', 720), 0, 2);
            foreach ($lines as $l => $line) {
                $g->text(104, $rowTop + 48 + $l * 38, $line, 28, '#ffffff', 'Bold');
            }
            if ($q['correct'] !== null) {
                $right = $q['yes'] === null ? null : ($q['correct'] ? $q['yes'] : 100 - $q['yes']);
                $g->rect(860, $rowTop + 22, 124, 52, 14, $q['correct'] ? '#22c55e' : '#ef4444');
                $g->text(922, $rowTop + 58, mb_strtoupper($q['correct'] ? __('Yes') : __('No')), 26, '#ffffff', 'Black', 'center');
                if ($right !== null) {
                    $g->text(922, $rowTop + 112, __(':percent% right', ['percent' => $right]), 20, '#cbd5e1', 'SemiBold', 'center');
                }
            }
        }

        return $g->png();
    }

    /** Tło, logo, numer kolejki (prawy górny róg), numer strony i stopka z adresem. */
    private static function frame(string $eyebrow, string $page = ''): Graphic
    {
        $g = OgImage::canvas(self::WIDTH, self::HEIGHT, 620);
        OgImage::brand($g, 64, 64, '#ffffff', 88);
        if ($eyebrow !== '') {
            $w = $g->measure(mb_strtoupper($eyebrow), 24, 'Black') + 40;
            $g->rect(1016 - $w, 84, $w, 50, 25, '#ffffff', 0.14);
            $g->text(1016 - intdiv($w, 2), 118, mb_strtoupper($eyebrow), 24, '#ffffff', 'Black', 'center');
        }
        if ($page !== '') {
            $g->text(1016, 1222, $page, 28, self::SKY, 'Black', 'right');
        }
        OgImage::cta($g, 64, self::HEIGHT - 170, 0.9);
        $g->text(1016, self::HEIGHT - 82, '#LECHTYPER', 30, self::GOLD, 'Black', 'right');

        return $g;
    }

    /** Tytuł (złoty, duży) i podtytuł; zwraca y pod nimi. */
    private static function heading(Graphic $g, int $y, string $title, string $subtitle): int
    {
        $title = mb_strtoupper($title);
        $size = $g->fitSize($title, 76, 'Black', 952, 40);
        $g->text(64, $y, $title, $size, self::GOLD, 'Black');
        if ($subtitle !== '') {
            foreach (array_slice(self::wrap($g, $subtitle, 30, 'SemiBold', 952), 0, 2) as $line) {
                $y += 48;
                $g->text(64, $y, $line, 30, '#dbeafe', 'SemiBold');
            }
        }

        return $y;
    }

    /**
     * Zawijanie tekstu po słowach do szerokości.
     *
     * @return list<string>
     */
    private static function wrap(Graphic $g, string $text, int $size, string $weight, int $width): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            $try = $line === '' ? $word : $line.' '.$word;
            if ($line !== '' && $g->measure($try, $size, $weight) > $width) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }
}
