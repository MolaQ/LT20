<?php

namespace App\Support;

use GdImage;
use RuntimeException;

/**
 * Herb drużyny w GD (grafiki z serwera: podgląd linków, tabela do mediów społecznościowych, 09.12.2026). Te same dane
 * co App\Support\Crest::svg: ścieżki SVG (M, L, H, V, C, S, Q, A, Z) zamieniamy na wielokąty i wypełniamy linia po linii
 * regułą evenodd, z przycięciem do kształtu tarczy. Rysujemy w potrójnej rozdzielczości i zmniejszamy (gładkie krawędzie).
 */
final class CrestRaster
{
    private const OVERSAMPLE = 3;

    /**
     * Przezroczysty obrazek herbu o szerokości $size (wysokość 1,2 × $size).
     *
     * @param  array<string, mixed>  $spec
     */
    public static function render(array $spec, int $size, bool $detail = true): GdImage
    {
        $size = max(8, $size);
        $scale = $size * self::OVERSAMPLE / 100;
        $w = (int) ceil(100 * $scale);
        $h = (int) ceil(120 * $scale);
        $big = self::canvas($w, $h);
        $color = fn (string $part, string $fallback) => Crest::COLORS[(string) ($spec[$part] ?? '')][1] ?? $fallback;
        $paint = function (string $hex) use ($big): int {
            [$r, $g, $b] = Graphic::rgb($hex);

            return (int) imagecolorallocatealpha($big, $r, $g, $b, 0);
        };

        if (! empty($spec['bot'])) {
            $shape = self::path(Crest::BOT_SHAPE, $scale);
            self::fill($big, $shape, $paint($color('primary', '#facc15')));
            self::outline($big, $shape, $paint($color('border', '#0b2f74')), 6 * $scale);
            self::fill($big, self::path(Crest::BOT_SYMBOL, $scale * 1.85, 28 * $scale, 30 * $scale), $paint($color('ink', '#0b2f74')), $shape);

            return self::shrink($big, $size);
        }

        $shapeKey = array_key_exists((string) ($spec['shape'] ?? ''), Crest::SHAPES) ? (string) $spec['shape'] : 'flat-heater';
        $shape = self::path(Crest::SHAPES[$shapeKey][1], $scale);
        $border = $color('border', '#ffffff');

        self::fill($big, $shape, $paint($color('primary', '#0b2f74')));
        $division = Crest::DIVISIONS[(string) ($spec['division'] ?? '')][1] ?? '';
        if ($division !== '') {
            self::fill($big, self::fragment($division, $scale), $paint($color('secondary', '#ffffff')), $shape);
        }

        $symbol = $detail && Crest::symbols() ? Crest::placement((string) ($spec['symbol'] ?? '')) : null;
        if ($symbol !== null) {
            [$path, $k, $tx, $ty] = $symbol;
            self::fill($big, self::path($path, $scale * $k, $tx * $scale, $ty * $scale), $paint($color('ink', '#ffffff')), $shape);
        }
        self::outline($big, $shape, $paint($border), 6 * $scale);

        return self::shrink($big, $size);
    }

    /* ------------------------------------------------------------------
     | Rysowanie
     * ----------------------------------------------------------------*/

    private static function canvas(int $w, int $h): GdImage
    {
        $img = imagecreatetruecolor(max(1, $w), max(1, $h));
        if ($img === false) {
            throw new RuntimeException('Cannot create the image.');
        }
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefilledrectangle($img, 0, 0, $w, $h, (int) imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagealphablending($img, true);

        return $img;
    }

    private static function shrink(GdImage $big, int $size): GdImage
    {
        $out = self::canvas($size, (int) round($size * 1.2));
        imagealphablending($out, false);
        imagecopyresampled($out, $big, 0, 0, 0, 0, imagesx($out), imagesy($out), imagesx($big), imagesy($big));
        imagealphablending($out, true);

        return $out;
    }

    /**
     * Wypełnienie evenodd linia po linii, opcjonalnie tylko wewnątrz $clip.
     *
     * @param  list<list<array{0: float, 1: float}>>  $polys
     * @param  list<list<array{0: float, 1: float}>>|null  $clip
     */
    private static function fill(GdImage $img, array $polys, int $color, ?array $clip = null): void
    {
        $height = imagesy($img);
        for ($y = 0; $y < $height; $y++) {
            $spans = self::spans($polys, $y + 0.5);
            if ($clip !== null) {
                $spans = self::intersect($spans, self::spans($clip, $y + 0.5));
            }
            foreach ($spans as [$x0, $x1]) {
                $a = (int) round($x0);
                $b = (int) round($x1) - 1;
                if ($b >= $a) {
                    imageline($img, $a, $y, $b, $y, $color);
                }
            }
        }
    }

    /**
     * Obrys wielokątów grubą linią z kółkami w narożnikach (gładkie łączenia).
     *
     * @param  list<list<array{0: float, 1: float}>>  $polys
     */
    private static function outline(GdImage $img, array $polys, int $color, float $width): void
    {
        $t = max(1, (int) round($width));
        imagesetthickness($img, $t);
        foreach ($polys as $poly) {
            $n = count($poly);
            for ($i = 0; $i < $n; $i++) {
                [$x0, $y0] = $poly[$i];
                [$x1, $y1] = $poly[($i + 1) % $n];
                imageline($img, (int) round($x0), (int) round($y0), (int) round($x1), (int) round($y1), $color);
                imagefilledellipse($img, (int) round($x0), (int) round($y0), $t, $t, $color);
            }
        }
        imagesetthickness($img, 1);
    }

    /**
     * Odcinki wiersza $y wewnątrz wielokątów (evenodd).
     *
     * @param  list<list<array{0: float, 1: float}>>  $polys
     * @return list<array{0: float, 1: float}>
     */
    private static function spans(array $polys, float $y): array
    {
        $xs = [];
        foreach ($polys as $poly) {
            $n = count($poly);
            for ($i = 0; $i < $n; $i++) {
                [$x0, $y0] = $poly[$i];
                [$x1, $y1] = $poly[($i + 1) % $n];
                if (($y0 <= $y && $y1 > $y) || ($y1 <= $y && $y0 > $y)) {
                    $xs[] = $x0 + ($y - $y0) / ($y1 - $y0) * ($x1 - $x0);
                }
            }
        }
        sort($xs);
        $spans = [];
        for ($i = 0; $i + 1 < count($xs); $i += 2) {
            $spans[] = [$xs[$i], $xs[$i + 1]];
        }

        return $spans;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $a
     * @param  list<array{0: float, 1: float}>  $b
     * @return list<array{0: float, 1: float}>
     */
    private static function intersect(array $a, array $b): array
    {
        $out = [];
        foreach ($a as [$a0, $a1]) {
            foreach ($b as [$b0, $b1]) {
                $lo = max($a0, $b0);
                $hi = min($a1, $b1);
                if ($hi > $lo) {
                    $out[] = [$lo, $hi];
                }
            }
        }

        return $out;
    }

    /* ------------------------------------------------------------------
     | Ścieżki SVG na wielokąty
     * ----------------------------------------------------------------*/

    /**
     * Fragment podziału pola (rect, polygon, path) na wielokąty.
     *
     * @return list<list<array{0: float, 1: float}>>
     */
    private static function fragment(string $svg, float $scale): array
    {
        $polys = [];
        preg_match_all('/<(rect|polygon|path)\b([^>]*)\/?>/', $svg, $tags, PREG_SET_ORDER);
        foreach ($tags as [, $tag, $attrs]) {
            preg_match_all('/([a-z]+)="([^"]*)"/', $attrs, $pairs, PREG_SET_ORDER);
            $a = [];
            foreach ($pairs as [, $key, $value]) {
                $a[$key] = $value;
            }
            if ($tag === 'rect') {
                [$x, $y, $w, $h] = [(float) ($a['x'] ?? 0), (float) ($a['y'] ?? 0), (float) ($a['width'] ?? 0), (float) ($a['height'] ?? 0)];
                $polys[] = array_map(fn ($p) => [$p[0] * $scale, $p[1] * $scale], [[$x, $y], [$x + $w, $y], [$x + $w, $y + $h], [$x, $y + $h]]);
            } elseif ($tag === 'polygon') {
                $n = self::numbers($a['points'] ?? '');
                $poly = [];
                for ($i = 0; $i + 1 < count($n); $i += 2) {
                    $poly[] = [$n[$i] * $scale, $n[$i + 1] * $scale];
                }
                $polys[] = $poly;
            } else {
                array_push($polys, ...self::path($a['d'] ?? '', $scale));
            }
        }

        return $polys;
    }

    /** @return list<float> */
    private static function numbers(string $text): array
    {
        preg_match_all('/-?(?:\d+\.?\d*|\.\d+)(?:e-?\d+)?/i', $text, $m);

        return array_map('floatval', $m[0]);
    }

    /**
     * Argumenty łuku: flagi (4. i 5. liczba) mogą być zapisane bez odstępów, np. „a1 1 0 011 1”.
     *
     * @return list<float>
     */
    private static function arcNumbers(string $text): array
    {
        $out = [];
        $pos = 0;
        $len = strlen($text);
        while ($pos < $len) {
            $flag = in_array(count($out) % 7, [3, 4], true);
            $pattern = $flag ? '/[\s,]*([01])/A' : '/[\s,]*(-?(?:\d+\.?\d*|\.\d+)(?:e-?\d+)?)/Ai';
            if (! preg_match($pattern, $text, $m, 0, $pos)) {
                break;
            }
            $out[] = (float) $m[1];
            $pos += strlen($m[0]);
        }

        return $out;
    }

    /**
     * Ścieżka SVG (bez przekształceń w samej ścieżce) jako wielokąty, przeskalowana i przesunięta.
     *
     * @return list<list<array{0: float, 1: float}>>
     */
    public static function path(string $d, float $scale = 1.0, float $dx = 0.0, float $dy = 0.0): array
    {
        preg_match_all('/([MmLlHhVvCcSsQqTtAaZz])([^MmLlHhVvCcSsQqTtAaZz]*)/', $d, $parts, PREG_SET_ORDER);
        $polys = [];
        $poly = [];
        $x = $y = $sx = $sy = 0.0;
        $ctrl = null; // ostatni punkt kontrolny (S, T)
        $put = function (float $px, float $py) use (&$poly, $scale, $dx, $dy) {
            $poly[] = [$px * $scale + $dx, $py * $scale + $dy];
        };
        $close = function () use (&$poly, &$polys) {
            if (count($poly) > 2) {
                $polys[] = $poly;
            }
            $poly = [];
        };

        foreach ($parts as [, $cmd, $args]) {
            $up = strtoupper($cmd);
            $n = $up === 'A' ? self::arcNumbers($args) : self::numbers($args);
            $rel = ctype_lower($cmd);
            $i = 0;
            do {
                $ox = $rel ? $x : 0.0;
                $oy = $rel ? $y : 0.0;
                switch ($up) {
                    case 'M':
                        if ($i === 0) {
                            $close();
                            $x = $ox + ($n[$i] ?? 0);
                            $y = $oy + ($n[$i + 1] ?? 0);
                            [$sx, $sy] = [$x, $y];
                            $put($x, $y);
                        } else {
                            $x = $ox + $n[$i];
                            $y = $oy + $n[$i + 1];
                            $put($x, $y);
                        }
                        $i += 2;
                        $ctrl = null;
                        break;
                    case 'L':
                        $x = $ox + $n[$i];
                        $y = $oy + $n[$i + 1];
                        $put($x, $y);
                        $i += 2;
                        $ctrl = null;
                        break;
                    case 'H':
                        $x = $ox + $n[$i];
                        $put($x, $y);
                        $i += 1;
                        $ctrl = null;
                        break;
                    case 'V':
                        $y = $oy + $n[$i];
                        $put($x, $y);
                        $i += 1;
                        $ctrl = null;
                        break;
                    case 'C':
                    case 'S':
                        if ($up === 'C') {
                            [$x1, $y1] = [$ox + $n[$i], $oy + $n[$i + 1]];
                            $i += 2;
                        } else {
                            [$x1, $y1] = $ctrl === null ? [$x, $y] : [2 * $x - $ctrl[0], 2 * $y - $ctrl[1]];
                        }
                        [$x2, $y2, $ex, $ey] = [$ox + $n[$i], $oy + $n[$i + 1], $ox + $n[$i + 2], $oy + $n[$i + 3]];
                        $i += 4;
                        for ($k = 1; $k <= 12; $k++) {
                            $t = $k / 12;
                            $u = 1 - $t;
                            $put($u ** 3 * $x + 3 * $u * $u * $t * $x1 + 3 * $u * $t * $t * $x2 + $t ** 3 * $ex,
                                $u ** 3 * $y + 3 * $u * $u * $t * $y1 + 3 * $u * $t * $t * $y2 + $t ** 3 * $ey);
                        }
                        [$ctrl, $x, $y] = [[$x2, $y2], $ex, $ey];
                        break;
                    case 'Q':
                    case 'T':
                        if ($up === 'Q') {
                            [$x1, $y1] = [$ox + $n[$i], $oy + $n[$i + 1]];
                            $i += 2;
                        } else {
                            [$x1, $y1] = $ctrl === null ? [$x, $y] : [2 * $x - $ctrl[0], 2 * $y - $ctrl[1]];
                        }
                        [$ex, $ey] = [$ox + $n[$i], $oy + $n[$i + 1]];
                        $i += 2;
                        for ($k = 1; $k <= 10; $k++) {
                            $t = $k / 10;
                            $u = 1 - $t;
                            $put($u * $u * $x + 2 * $u * $t * $x1 + $t * $t * $ex, $u * $u * $y + 2 * $u * $t * $y1 + $t * $t * $ey);
                        }
                        [$ctrl, $x, $y] = [[$x1, $y1], $ex, $ey];
                        break;
                    case 'A':
                        [$rx, $ry, $rot, $large, $sweep, $ex, $ey] = [$n[$i], $n[$i + 1], $n[$i + 2], $n[$i + 3], $n[$i + 4], $ox + $n[$i + 5], $oy + $n[$i + 6]];
                        $i += 7;
                        foreach (self::arc($x, $y, $rx, $ry, $rot, (bool) $large, (bool) $sweep, $ex, $ey) as [$px, $py]) {
                            $put($px, $py);
                        }
                        [$x, $y] = [$ex, $ey];
                        $ctrl = null;
                        break;
                    case 'Z':
                        [$x, $y] = [$sx, $sy];
                        $close();
                        $ctrl = null;
                        break;
                }
            } while ($up !== 'Z' && $i < count($n));
        }
        $close();

        return $polys;
    }

    /**
     * Łuk eliptyczny SVG (zapis końcowy) jako punkty, bez punktu startowego.
     *
     * @return list<array{0: float, 1: float}>
     */
    private static function arc(float $x0, float $y0, float $rx, float $ry, float $rot, bool $large, bool $sweep, float $x1, float $y1): array
    {
        if ($rx == 0.0 || $ry == 0.0) {
            return [[$x1, $y1]];
        }
        $phi = deg2rad($rot);
        [$cos, $sin] = [cos($phi), sin($phi)];
        $dx = ($x0 - $x1) / 2;
        $dy = ($y0 - $y1) / 2;
        $xp = $cos * $dx + $sin * $dy;
        $yp = -$sin * $dx + $cos * $dy;
        $rx = abs($rx);
        $ry = abs($ry);
        $lambda = ($xp * $xp) / ($rx * $rx) + ($yp * $yp) / ($ry * $ry);
        if ($lambda > 1) {
            $rx *= sqrt($lambda);
            $ry *= sqrt($lambda);
        }
        $num = $rx * $rx * $ry * $ry - $rx * $rx * $yp * $yp - $ry * $ry * $xp * $xp;
        $den = $rx * $rx * $yp * $yp + $ry * $ry * $xp * $xp;
        $coef = ($large !== $sweep ? 1 : -1) * sqrt(max(0, $num / $den));
        $cxp = $coef * $rx * $yp / $ry;
        $cyp = -$coef * $ry * $xp / $rx;
        $cx = $cos * $cxp - $sin * $cyp + ($x0 + $x1) / 2;
        $cy = $sin * $cxp + $cos * $cyp + ($y0 + $y1) / 2;
        $angle = fn ($ux, $uy, $vx, $vy) => atan2($ux * $vy - $uy * $vx, $ux * $vx + $uy * $vy);
        $start = $angle(1, 0, ($xp - $cxp) / $rx, ($yp - $cyp) / $ry);
        $delta = $angle(($xp - $cxp) / $rx, ($yp - $cyp) / $ry, (-$xp - $cxp) / $rx, (-$yp - $cyp) / $ry);
        if (! $sweep && $delta > 0) {
            $delta -= 2 * M_PI;
        } elseif ($sweep && $delta < 0) {
            $delta += 2 * M_PI;
        }
        $steps = max(4, (int) ceil(abs($delta) / (M_PI / 24)));
        $points = [];
        for ($k = 1; $k <= $steps; $k++) {
            $a = $start + $delta * $k / $steps;
            $points[] = [$cx + $rx * cos($a) * $cos - $ry * sin($a) * $sin, $cy + $rx * cos($a) * $sin + $ry * sin($a) * $cos];
        }

        return $points;
    }
}
