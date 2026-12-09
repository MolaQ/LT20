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
 * muszą odcinać się od pola. Herby botów mają stały kształt z czipem, więc ich rdzeń to kolory pola, obramowania i czipu.
 * Całość działa tylko przy włączonym module Modules::CRESTS.
 */
final class Crests
{
    private const CACHE = 'crests.map';

    /** @var array{u: array<int, array<string, mixed>>, b: array<int, array<string, mixed>>}|null */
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
        [$kind, $id] = match (true) {
            $team instanceof SeasonTeam => $team->user_id ? ['u', $team->user_id] : ['b', $team->bot_id],
            $team instanceof User => ['u', $team->getKey()],
            $team instanceof Bot => ['b', $team->getKey()],
            default => [null, null],
        };
        if ($kind === null || ! $id) {
            return null;
        }

        $known = self::map()[$kind][(int) $id] ?? null;
        if ($known !== null) {
            return $known;
        }

        $model = $kind === 'u' ? User::query()->find($id) : Bot::query()->find($id);
        if (! $model instanceof User && ! $model instanceof Bot) {
            return null;
        }

        return is_array($model->crest) && $model->crest !== [] ? $model->crest : self::assign($model);
    }

    /**
     * Wszystkie przydzielone herby: 'u' => [id gracza => herb], 'b' => [id bota => herb].
     *
     * @return array{u: array<int, array<string, mixed>>, b: array<int, array<string, mixed>>}
     */
    public static function map(): array
    {
        if (self::$map !== null) {
            return self::$map;
        }

        /** @var array{u: array<int, array<string, mixed>>, b: array<int, array<string, mixed>>} $map */
        $map = Cache::rememberForever(self::CACHE, function () {
            $read = fn (Builder $query) => $query->whereNotNull('crest')->pluck('crest', 'id')
                ->map(fn ($json) => is_string($json) ? json_decode($json, true) : $json)
                ->filter(fn ($crest) => is_array($crest))->all();

            return ['u' => $read(DB::table('users')), 'b' => $read(DB::table('bots'))];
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
    public static function assign(User|Bot $team): array
    {
        $bot = $team instanceof Bot;
        for ($try = 0; $try < 40; $try++) {
            $spec = $bot ? self::randomBot() : self::random();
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
        return $bot ? self::randomBot() : self::random();
    }

    /**
     * Zapis herbu wybranego w edytorze (premium). Zwraca false, gdy taki rdzeń ma już inna drużyna.
     *
     * @param  array<string, mixed>  $spec
     */
    public static function save(User $user, array $spec): bool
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
            $user->forceFill(['crest' => $spec, 'crest_core' => $core])->saveQuietly();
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

    /** Przydziela herby wszystkim graczom i botom, którzy jeszcze go nie mają. Zwraca liczbę nowych herbów. */
    public static function fill(): int
    {
        $count = 0;
        foreach ([User::query(), Bot::query()] as $query) {
            // lazyById, bo zapis zmienia warunek whereNull (zwykłe stronicowanie przeskakiwałoby wiersze).
            foreach ($query->whereNull('crest')->lazyById(200) as $team) {
                self::assign($team);
                $count++;
            }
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
        foreach (['shape' => Crest::SHAPES, 'division' => Crest::DIVISIONS, 'primary' => Crest::COLORS, 'secondary' => Crest::COLORS, 'border' => Crest::COLORS, 'symbol' => Crest::SYMBOLS, 'ink' => Crest::COLORS] as $part => $allowed) {
            $value = (string) ($spec[$part] ?? '');
            if (! array_key_exists($value, $allowed)) {
                return null;
            }
            $out[$part] = $value;
        }

        if (! self::contrasts($out['primary'], $out['border']) || (Crest::symbols() && ! self::contrasts($out['primary'], $out['ink']))
            || ($out['division'] !== 'plain' && $out['primary'] === $out['secondary'])) {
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
        if (! empty($spec['bot'])) {
            return 'bot:'.($spec['primary'] ?? '').':'.($spec['border'] ?? '').':'.($spec['ink'] ?? '');
        }

        // Pole bez podziału nie ma drugiego koloru: rdzeń to kształt i jeden kolor.
        $secondary = ($spec['division'] ?? '') === 'plain' ? '-' : ($spec['secondary'] ?? '');

        return ($spec['shape'] ?? '').':'.($spec['division'] ?? '').':'.($spec['primary'] ?? '').':'.$secondary;
    }

    /** @return array<string, string> */
    public static function random(): array
    {
        $colors = array_keys(Crest::COLORS);
        $primary = $colors[array_rand($colors)];
        $division = (string) array_rand(Crest::DIVISIONS);
        $pick = fn (callable $ok) => self::pick(array_values(array_filter($colors, $ok)), $primary);

        $secondary = $pick(fn ($c) => self::contrasts($primary, $c));
        $border = $pick(fn ($c) => self::contrasts($primary, $c) || ($division !== 'plain' && $c === $secondary));
        $ink = $pick(fn ($c) => self::contrasts($primary, $c) && $c !== $border);

        return [
            'shape' => (string) array_rand(Crest::SHAPES),
            'division' => $division,
            'primary' => $primary,
            'secondary' => $secondary,
            'border' => $border,
            'symbol' => (string) array_rand(Crest::SYMBOLS),
            'ink' => $ink,
        ];
    }

    /** @return array<string, mixed> */
    public static function randomBot(): array
    {
        $colors = array_keys(Crest::COLORS);
        $primary = $colors[array_rand($colors)];
        $pick = fn (callable $ok) => self::pick(array_values(array_filter($colors, $ok)), $primary);
        $ink = $pick(fn ($c) => self::contrasts($primary, $c));
        $border = $pick(fn ($c) => $c !== $primary && $c !== $ink);

        return ['bot' => true, 'primary' => $primary, 'border' => $border, 'ink' => $ink];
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
