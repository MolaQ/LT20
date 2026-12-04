<?php

namespace App\Support;

/**
 * Wynik meczu Lecha do wyświetlenia: zawsze w kolejności gospodarz:gość, jak w prawdziwym meczu.
 * W bazie typy i wyniki są trzymane z perspektywy Lecha (lech_goals, opponent_goals) i tak zostają:
 * tu zmienia się tylko kolejność liczb na ekranie (mecz wyjazdowy: najpierw gole rywala).
 */
final class ScoreLine
{
    /** "2:1" w kolejności gospodarz:gość z goli Lecha i rywala. */
    public static function format(bool $lechHome, int|string|null $lech, int|string|null $opponent, string $separator = ':'): string
    {
        return $lechHome ? $lech.$separator.$opponent : $opponent.$separator.$lech;
    }

    /**
     * Para [gole gospodarza, gole gościa] z goli Lecha i rywala (albo odwrotnie: zamiana jest symetryczna,
     * więc ta sama funkcja zamienia parę gospodarz:gość z powrotem na [Lech, rywal]).
     *
     * @return array{0: int, 1: int}
     */
    public static function pair(bool $lechHome, int $lech, int $opponent): array
    {
        return $lechHome ? [$lech, $opponent] : [$opponent, $lech];
    }

    /** Zamienia napis "lech:rywal" (np. klucz z grupowania typów) na "gospodarz:gość". */
    public static function flip(bool $lechHome, string $score): string
    {
        if ($lechHome || ! str_contains($score, ':')) {
            return $score;
        }

        [$lech, $opponent] = explode(':', $score, 2);

        return $opponent.':'.$lech;
    }
}
