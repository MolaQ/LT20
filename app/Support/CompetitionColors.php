<?php

namespace App\Support;

use App\Enums\League;
use App\Models\Competition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Barwy rozgrywek: tło (gradient bg1 -> bg2), akcent (obwódki, litery, korona, ramka trofeum) i tekst na tle.
 * Klucz to Competition::trophyKey() (league_1 … league_11, cup, champions, europa, conference, legends),
 * więc barwy są spójne z trofeami. Domyślne wartości poniżej, zmiany z panelu (dashboard/competition-colors)
 * w tabeli competition_colors. Ligi płyną jak tęcza (18.12.2026): Ekstraklasa niebieska, przez turkus i zieleń do
 * bursztynu, pomarańczu i czerwieni (V liga, Okręgowa, A klasa), potem brąz (B klasa), czerń (C klasa) i kreda (podwórkowa).
 * Użycie w widokach: style="{{ CompetitionColors::style($key) }}" i klasy comp-banner, comp-badge, comp-chip (app.css).
 */
class CompetitionColors
{
    /** @var array<string, array{bg1: string, bg2: string, accent: string, ink: string}> */
    public const DEFAULTS = [
        'league_1' => ['bg1' => '#0b2f74', 'bg2' => '#1d4ed8', 'accent' => '#ffffff', 'ink' => '#ffffff'],
        'league_2' => ['bg1' => '#075985', 'bg2' => '#0ea5e9', 'accent' => '#e0f2fe', 'ink' => '#ffffff'],
        'league_3' => ['bg1' => '#134e4a', 'bg2' => '#0d9488', 'accent' => '#ccfbf1', 'ink' => '#ffffff'],
        'league_4' => ['bg1' => '#14532d', 'bg2' => '#16a34a', 'accent' => '#dcfce7', 'ink' => '#ffffff'],
        'league_5' => ['bg1' => '#365314', 'bg2' => '#65a30d', 'accent' => '#ecfccb', 'ink' => '#ffffff'],
        'league_6' => ['bg1' => '#713f12', 'bg2' => '#ca8a04', 'accent' => '#fef3c7', 'ink' => '#ffffff'],
        'league_7' => ['bg1' => '#7c2d12', 'bg2' => '#ea580c', 'accent' => '#ffedd5', 'ink' => '#ffffff'],
        'league_8' => ['bg1' => '#7f1d1d', 'bg2' => '#dc2626', 'accent' => '#fee2e2', 'ink' => '#ffffff'],
        'league_9' => ['bg1' => '#3b2414', 'bg2' => '#8b5a2b', 'accent' => '#f5deb3', 'ink' => '#ffffff'],
        'league_10' => ['bg1' => '#0a0a0a', 'bg2' => '#27272a', 'accent' => '#f5f5f0', 'ink' => '#f5f5f0'],
        'league_11' => ['bg1' => '#d6d3d1', 'bg2' => '#fafaf9', 'accent' => '#44403c', 'ink' => '#1c1917'],
        'cup' => ['bg1' => '#0a1733', 'bg2' => '#1e3a8a', 'accent' => '#d7dde6', 'ink' => '#ffffff'],
        'champions' => ['bg1' => '#2e1065', 'bg2' => '#6d28d9', 'accent' => '#e7c35a', 'ink' => '#ffffff'],
        'europa' => ['bg1' => '#0f141c', 'bg2' => '#2b3442', 'accent' => '#f97316', 'ink' => '#ffffff'],
        'conference' => ['bg1' => '#022c22', 'bg2' => '#047857', 'accent' => '#a3e635', 'ink' => '#ffffff'],
        'legends' => ['bg1' => '#071a2b', 'bg2' => '#0e6e80', 'accent' => '#a5f3fc', 'ink' => '#ffffff'],
    ];

    /**
     * Barwy spoza rozgrywek (11.12.2026): sparingi (zakładka „Sparingi” w wynikach, tabela sezonu i trofeum Król Sparingów).
     * Edytowalne w panelu obok rozgrywek, ale nie należą do kolejności rozgrywek (order()), więc nie są trofeami mistrzów.
     *
     * @var array<string, array{bg1: string, bg2: string, accent: string, ink: string}>
     */
    public const EXTRA = [
        'friendlies' => ['bg1' => '#3b0a45', 'bg2' => '#86198f', 'accent' => '#f5d0fe', 'ink' => '#ffffff'],
    ];

    /** Rozgrywki z przerywaną („kredową”) obwódką: Liga podwórkowa. */
    public const DASHED = ['league_11'];

    /** @var array<string, array{bg1: string, bg2: string, accent: string, ink: string}>|null */
    private static ?array $cache = null;

    /**
     * Kolejność rozgrywek na stronie wyników i w panelu: ligi od Ekstraklasy do podwórkowej, Puchar Polski,
     * ligi europejskie (LM, LE, LK), Liga Legend.
     *
     * @return array<int, string>
     */
    public static function order(): array
    {
        return array_keys(self::DEFAULTS);
    }

    /** Pozycja klucza w kolejności (nieznane na końcu). */
    public static function rank(string $key): int
    {
        $index = array_search($key, self::order(), true);

        return $index === false ? 999 : (int) $index;
    }

    /** @return array<string, string> klucz => nazwa rozgrywek */
    public static function labels(): array
    {
        $labels = [];
        foreach (League::cases() as $league) {
            $labels['league_'.$league->value] = $league->label();
        }

        return $labels + [
            'cup' => 'Puchar Polski',
            'champions' => 'Liga Mistrzów',
            'europa' => 'Liga Europy',
            'conference' => 'Liga Konferencji',
            'legends' => 'Liga Legend',
        ];
    }

    /**
     * Domyślne barwy wszystkiego, co można zmienić w panelu: rozgrywki i EXTRA (sparingi).
     *
     * @return array<string, array{bg1: string, bg2: string, accent: string, ink: string}>
     */
    public static function defaults(): array
    {
        return self::DEFAULTS + self::EXTRA;
    }

    /** @return array<string, string> klucz => nazwa w panelu barw: rozgrywki, potem sparingi */
    public static function editableLabels(): array
    {
        return self::labels() + ['friendlies' => __('Friendly matches')];
    }

    /** @return array<string, array{bg1: string, bg2: string, accent: string, ink: string}> */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $colors = self::defaults();

        if (Schema::hasTable('competition_colors')) {
            foreach (DB::table('competition_colors')->get() as $row) {
                $key = (string) $row->key;
                if (isset($colors[$key])) {
                    $colors[$key] = ['bg1' => (string) $row->bg1, 'bg2' => (string) $row->bg2, 'accent' => (string) $row->accent, 'ink' => (string) $row->ink];
                }
            }
        }

        return self::$cache = $colors;
    }

    /** Po zapisie w panelu. */
    public static function flush(): void
    {
        self::$cache = null;
    }

    /** @return array{bg1: string, bg2: string, accent: string, ink: string} */
    public static function for(string $key): array
    {
        return self::all()[$key] ?? self::DEFAULTS['league_1'];
    }

    /** Zmienne CSS dla klas comp-banner, comp-badge, comp-chip. */
    public static function style(string $key): string
    {
        $c = self::for($key);

        return "--c-bg1: {$c['bg1']}; --c-bg2: {$c['bg2']}; --c-accent: {$c['accent']}; --c-ink: {$c['ink']};";
    }

    /**
     * Styl małej kropki rozgrywek (np. w pasku wyboru): gradient tła z obwódką w kolorze akcentu,
     * żeby jasne barwy (Liga podwórkowa) też były widoczne na białym tle.
     */
    public static function dotStyle(string $key): string
    {
        $c = self::for($key);

        return "background: linear-gradient(135deg, {$c['bg1']}, {$c['bg2']}); box-shadow: inset 0 0 0 1.5px {$c['accent']}, 0 0 0 1px rgb(0 0 0 / 0.15);";
    }

    public static function dashed(string $key): bool
    {
        return in_array($key, self::DASHED, true);
    }

    public static function keyOf(Competition $competition): string
    {
        return $competition->trophyKey();
    }
}
