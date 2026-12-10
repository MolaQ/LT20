<?php

namespace App\Support;

use App\Models\Bot;
use App\Models\SeasonTeam;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Przydział herbów bez powtórzeń (09.12.2026). Herb dostaje się przy pierwszym wyświetleniu (albo komendą crests:fill)
 * i zostaje na stałe. „Rdzeń” herbu (kształt, podział, kolor pierwszy i drugi) jest unikalny w tabeli (crest_core),
 * a obramowanie, symbol i jego kolor dokładają różnic. Kolory dobierane z kontrastem: drugi kolor, obramowanie i symbol
 * muszą odcinać się od pola. Wszystkie boty mają ten sam szary herb z czipem (bez zapisu w bazie).
 * Całość działa tylko przy włączonym module Modules::CRESTS.
 */
final class Crests
{
    private const CACHE = 'crests.map';

    /** Herb każdego bota: stonowana szara tarcza z czipem. */
    public const BOT = ['bot' => true, 'primary' => 'silver', 'border' => 'graphite', 'ink' => 'graphite'];

    /** Stonowane kolory obwódki przy losowaniu (biała tylko, gdy w polu jest biel). */
    private const BORDERS = ['black', 'graphite', 'navy', 'grey', 'silver'];

    /**
     * Klasyczne zestawienia barw do losowania (kolejność w parze bez znaczenia).
     *
     * @var list<array{0: string, 1: string}>
     */
    private const PAIRS = [
        ['navy', 'white'], ['blue', 'white'], ['red', 'white'], ['green', 'white'], ['black', 'white'], ['maroon', 'white'],
        ['purple', 'white'], ['sky', 'white'], ['teal', 'white'], ['orange', 'white'], ['red', 'black'], ['yellow', 'black'],
        ['orange', 'black'], ['gold', 'black'], ['green', 'black'], ['yellow', 'blue'], ['yellow', 'navy'], ['gold', 'navy'],
        ['sky', 'navy'], ['red', 'blue'], ['red', 'navy'], ['maroon', 'sky'], ['maroon', 'gold'], ['green', 'yellow'],
        ['red', 'yellow'], ['purple', 'gold'], ['teal', 'gold'], ['silver', 'navy'], ['silver', 'black'], ['silver', 'maroon'],
        ['blue', 'sky'], ['green', 'gold'],
    ];

    /** @var array<int, array<string, mixed>>|null */
    private static ?array $map = null;

    public static function enabled(): bool
    {
        return Modules::enabled(Modules::CRESTS);
    }

    /**
     * Herb zespołu z listy sezonu, gracza albo bota (przydzielany przy pierwszym użyciu). Czyta z mapy wszystkich herbów
     * (dwa zapytania, w pamięci podręcznej), więc nie zależy od tego, jakie kolumny zespołu wczytała strona.
     *
     * @return array<string, mixed>|null
     */
    public static function of(mixed $team): ?array
    {
        // Wszystkie boty mają ten sam, stonowany szary herb.
        if ($team instanceof Bot || ($team instanceof SeasonTeam && ! $team->user_id && $team->bot_id)) {
            return self::BOT;
        }
        $id = match (true) {
            $team instanceof SeasonTeam => $team->user_id,
            $team instanceof User => $team->getKey(),
            default => null,
        };
        if (! $id) {
            return null;
        }

        $known = self::map()[(int) $id] ?? null;
        if ($known !== null) {
            return $known;
        }

        $model = User::query()->find($id);
        if (! $model instanceof User) {
            return null;
        }

        return is_array($model->crest) && $model->crest !== [] ? $model->crest : self::assign($model);
    }

    /**
     * Herb po samym id gracza (zestawienia z tablicami zamiast modeli); bot = wspólny herb botów.
     *
     * @return array<string, mixed>|null
     */
    public static function ofUser(?int $userId, bool $bot = false): ?array
    {
        if ($bot) {
            return self::BOT;
        }
        if (! $userId) {
            return null;
        }

        return self::map()[$userId] ?? self::of(User::query()->find($userId));
    }

    /**
     * Wszystkie przydzielone herby graczy: id gracza => herb.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function map(): array
    {
        if (self::$map !== null) {
            return self::$map;
        }

        /** @var array<int, array<string, mixed>> $map */
        $map = Cache::rememberForever(self::CACHE, function () {
            $read = fn (Builder $query) => $query->whereNotNull('crest')->pluck('crest', 'id')
                ->map(fn ($json) => is_string($json) ? json_decode($json, true) : $json)
                ->filter(fn ($crest) => is_array($crest))->all();

            return $read(DB::table('users'));
        });

        return self::$map = $map;
    }

    private static function forget(): void
    {
        self::$map = null;
        Cache::forget(self::CACHE);
    }

    /**
     * Losuje i zapisuje herb bez powtórzenia rdzenia (przy kolizji z równoległym zapisem próbuje jeszcze raz).
     *
     * @return array<string, mixed>
     */
    public static function assign(User $team): array
    {
        for ($try = 0; $try < 40; $try++) {
            $spec = self::random();
            $core = self::core($spec);
            if ($team->newQuery()->where('crest_core', $core)->exists()) {
                continue;
            }
            try {
                $team->forceFill(['crest' => $spec, 'crest_core' => $core])->saveQuietly();
                self::forget();

                return $spec;
            } catch (QueryException) {
                continue;
            }
        }

        // Praktycznie nieosiągalne (dziesiątki tysięcy rdzeni na ~1000 drużyn): herb bez zapisu, losowany co wyświetlenie.
        return self::random();
    }

    /**
     * Zapis herbu wybranego w edytorze (gracz premium albo administrator w panelu Herby drużyn). Zwraca false, gdy taki
     * rdzeń ma już inna drużyna. Zmiana przez gracza zostawia znacznik crest_by_user_at, przez administratora go czyści.
     *
     * @param  array<string, mixed>  $spec
     */
    public static function save(User $user, array $spec, bool $byUser = true): bool
    {
        $spec = self::clean($spec);
        if ($spec === null) {
            return false;
        }
        $core = self::core($spec);
        if (User::query()->where('crest_core', $core)->whereKeyNot($user->getKey())->exists()) {
            return false;
        }
        try {
            $user->forceFill(['crest' => $spec, 'crest_core' => $core, 'crest_by_user_at' => $byUser ? now() : null])->saveQuietly();
            self::forget();
        } catch (QueryException) {
            return false;
        }
        PageCache::flush();

        return true;
    }

    /**
     * Czy rdzeń herbu jest wolny (podgląd w edytorze).
     *
     * @param  array<string, mixed>  $spec
     */
    public static function available(array $spec, ?User $except = null): bool
    {
        $spec = self::clean($spec);

        return $spec !== null && ! User::query()->where('crest_core', self::core($spec))
            ->when($except, fn ($q) => $q->whereKeyNot($except->getKey()))->exists();
    }

    /** Przydziela herby wszystkim graczom, którzy jeszcze go nie mają. Zwraca liczbę nowych herbów. */
    public static function fill(): int
    {
        $count = 0;
        // lazyById, bo zapis zmienia warunek whereNull (zwykłe stronicowanie przeskakiwałoby wiersze).
        foreach (User::query()->whereNull('crest')->lazyById(200) as $user) {
            self::assign($user);
            $count++;
        }

        return $count;
    }

    /**
     * Sprawdza i porządkuje herb z formularza: same znane elementy, kontrast jak przy losowaniu.
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, string>|null
     */
    public static function clean(array $spec): ?array
    {
        $out = [];
        if (isset($spec['symbol'])) {
            $spec['symbol'] = Crest::symbolKey((string) $spec['symbol']) ?? $spec['symbol'];
        }
        foreach (['shape' => Crest::SHAPES, 'division' => Crest::DIVISIONS, 'primary' => Crest::COLORS, 'secondary' => Crest::COLORS, 'border' => Crest::COLORS, 'symbol' => Crest::SYMBOLS, 'ink' => Crest::COLORS] as $part => $allowed) {
            $value = (string) ($spec[$part] ?? '');
            if (! array_key_exists($value, $allowed)) {
                return null;
            }
            $out[$part] = $value;
        }

        // Obwódka inna niż pole jednolite, drugi kolor inny niż pierwszy (symbol od pola, gdy symbole są włączone).
        if (($out['division'] === 'plain' && $out['border'] === $out['primary'])
            || ($out['division'] !== 'plain' && $out['primary'] === $out['secondary'])
            || (Crest::symbols() && ! self::contrasts($out['primary'], $out['ink']))) {
            return null;
        }

        return $out;
    }

    /** Czy dwa kolory odróżniają się wystarczająco (różna jasność albo wyraźnie inny odcień). */
    public static function contrasts(string $a, string $b): bool
    {
        if ($a === $b) {
            return false;
        }

        return abs(self::luminance($a) - self::luminance($b)) >= 0.25 || self::distance($a, $b) >= 200;
    }

    /** @param array<string, mixed> $spec */
    public static function core(array $spec): string
    {
        // Pole bez podziału nie ma drugiego koloru: rdzeń to kształt i jeden kolor.
        $secondary = ($spec['division'] ?? '') === 'plain' ? '-' : ($spec['secondary'] ?? '');

        return ($spec['shape'] ?? '').':'.($spec['division'] ?? '').':'.($spec['primary'] ?? '').':'.$secondary;
    }

    /**
     * Losowy herb z klasycznych zestawień barw (PAIRS), obwódka w stonowanym kolorze (BORDERS), biała tylko przy białym
     * polu. Co ósmy herb jest jednolity, reszta dwukolorowa (z obwódką trzy kolory).
     *
     * @return array<string, string>
     */
    public static function random(): array
    {
        [$primary, $secondary] = self::PAIRS[array_rand(self::PAIRS)];
        if (self::chance(2)) {
            [$primary, $secondary] = [$secondary, $primary];
        }
        $divisions = array_values(array_diff(array_keys(Crest::DIVISIONS), ['plain']));
        $plain = self::chance(8);
        $division = $plain ? 'plain' : (string) $divisions[array_rand($divisions)];
        if ($plain && in_array($primary, ['white', 'silver'], true)) {
            [$primary, $secondary] = [$secondary, $primary];
        }
        $used = $plain ? [$primary] : [$primary, $secondary];
        $borders = [];
        foreach (array_merge(self::BORDERS, in_array('white', $used, true) && $primary !== 'white' ? ['white'] : []) as $c) {
            if (self::borderFits($c, $used)) {
                $borders[] = $c;
            }
        }
        // Symbol leży też na drugim kolorze (pasy, ćwiartki): najlepiej kolor odróżniający się od obu, bo symbol nie ma obwódki.
        $inks = array_values(array_filter(array_keys(Crest::COLORS), fn ($c) => self::contrasts($primary, $c)));
        $both = array_values(array_filter($inks, fn ($c) => $plain || self::contrasts($secondary, $c)));
        $ink = self::pick($both !== [] ? $both : $inks, 'white');

        return [
            'shape' => (string) array_rand(Crest::SHAPES),
            'division' => $division,
            'primary' => $primary,
            'secondary' => $secondary,
            'border' => self::pick($borders, 'black'),
            'symbol' => (string) array_rand(Crest::SYMBOLS),
            'ink' => $ink,
        ];
    }

    /**
     * Czy kolor pasuje na obwódkę: inny niż kolory pola, tylko biała może powtarzać biel z pola.
     *
     * @param  list<string>  $field
     */
    private static function borderFits(string $color, array $field): bool
    {
        return ! in_array($color, $field, true) || ($color === 'white' && count($field) > 1);
    }

    /** Szansa 1 na $n. */
    private static function chance(int $n): bool
    {
        return mt_rand(1, max(1, $n)) === 1;
    }

    /** @param list<string> $options */
    private static function pick(array $options, string $fallback): string
    {
        return $options === [] ? $fallback : $options[array_rand($options)];
    }

    private static function luminance(string $color): float
    {
        [$r, $g, $b] = self::rgb($color);

        return (0.2126 * $r + 0.7152 * $g + 0.0722 * $b) / 255;
    }

    private static function distance(string $a, string $b): float
    {
        [$r1, $g1, $b1] = self::rgb($a);
        [$r2, $g2, $b2] = self::rgb($b);

        return sqrt(($r1 - $r2) ** 2 + ($g1 - $g2) ** 2 + ($b1 - $b2) ** 2);
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function rgb(string $color): array
    {
        $hex = ltrim(Crest::COLORS[$color][1] ?? '#000000', '#');

        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }
}
