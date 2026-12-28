<?php

namespace App\Support;

use App\Enums\Permission;
use App\Enums\RoleName;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Konta graczy na X (14.12.2026): osoba z uprawnieniem x-verify wpisuje zweryfikowany login gracza, a posty publikowane
 * na X z kolejki (pages::dashboard.x-queue) oznaczają graczy z grafiki: @login, w losowej kolejności, do ustawionej liczby oznaczeń.
 * Gracz domyślnie się zgadza i może wyłączyć oznaczanie w profilu; raz widzi okno z informacją (pages::home.x-notice).
 * Loginy trafiają do strony (atrybut data-x-handle przy herbie) tylko dla Admina, który publikuje na X.
 */
final class XAccounts
{
    /** Login na X: 1-15 znaków, litery, cyfry i podkreślenie. */
    public const PATTERN = '/^[A-Za-z0-9_]{1,15}$/';

    /**
     * Oznaczenia w jednym poście (23.12.2026): zamiast stałych 5 liczba ustawiana w kolejce publikacji na X
     * (domyślnie MAX_MENTIONS, czyli w praktyce wszyscy gracze z grafiki). Tekst może przekroczyć 280 znaków:
     * admin sam usuwa w X tych, którzy się nie mieszczą. Zapis w tabeli club_settings pod kluczem SETTING.
     */
    public const MAX_MENTIONS = 50;

    public const SETTING = 'x_max_mentions';

    private const CACHE = 'x-max-mentions';

    /** Ustawiona liczba oznaczeń w poście (1-MAX_MENTIONS). */
    public static function maxMentions(): int
    {
        try {
            $value = Cache::rememberForever(self::CACHE, fn () => (int) DB::table('club_settings')->where('key', self::SETTING)->value('value'));
        } catch (Throwable) {
            $value = 0;
        }

        return $value >= 1 ? min($value, self::MAX_MENTIONS) : self::MAX_MENTIONS;
    }

    public static function setMaxMentions(int $value): void
    {
        $value = max(1, min($value, self::MAX_MENTIONS));
        DB::table('club_settings')->upsert([['key' => self::SETTING, 'value' => (string) $value, 'created_at' => now(), 'updated_at' => now()]], ['key'], ['value', 'updated_at']);
        Cache::forget(self::CACHE);
    }

    /** Login z wpisu admina: bez @, spacji i adresu profilu (x.com/login, twitter.com/login). */
    public static function normalize(?string $value): string
    {
        $value = trim((string) $value);
        $value = (string) preg_replace('~^(https?://)?(www\.)?(x|twitter)\.com/~i', '', $value);

        return ltrim((string) strtok($value, '/?#'), '@') ?: '';
    }

    public static function valid(string $handle): bool
    {
        return (bool) preg_match(self::PATTERN, $handle);
    }

    /** Czy osoba może wpisywać i weryfikować konta na X. */
    public static function canVerify(?User $user): bool
    {
        return $user !== null && ($user->hasRole(RoleName::Admin->value) || $user->can(Permission::XVerify->value));
    }

    /** Zapis loginu (pusty = usunięcie) z autorem i czasem weryfikacji oraz wpisem w dzienniku zmian. */
    public static function verify(User $user, ?string $handle, User $by): void
    {
        $handle = self::normalize($handle);
        $old = $user->x_handle;
        $user->forceFill([
            'x_handle' => $handle !== '' ? $handle : null,
            'x_verified_at' => $handle !== '' ? now() : null,
            'x_verified_by' => $handle !== '' ? $by->id : null,
        ])->save();
        if ($old !== $user->x_handle) {
            Audit::log($handle !== '' ? 'x.verified' : 'x.removed', $user, ['x_handle' => $old], ['x_handle' => $user->x_handle]);
        }
    }

    /**
     * Gracze do oznaczenia: zweryfikowany login i zgoda (user_id => login).
     *
     * @return array<int, string>
     */
    public static function map(): array
    {
        return once(fn () => User::query()->whereNotNull('x_handle')->whereNotNull('x_verified_at')->where('x_mentions', true)
            ->pluck('x_handle', 'id')->map(fn ($h) => (string) $h)->all());
    }

    /**
     * Nazwy drużyn graczy do oznaczenia (user_id => nazwa drużyny albo gracza, jak w tabelach i opisach grafik).
     * Po nich tekst posta na X zamienia nazwę drużyny na @login (14.12.2026).
     *
     * @return array<int, string>
     */
    public static function teams(): array
    {
        return once(fn () => User::query()->whereIn('id', array_keys(self::map()))->get(['id', 'name', 'team_name'])
            ->mapWithKeys(fn (User $u) => [(int) $u->id => (string) ($u->team_name ?: $u->name)])->all());
    }

    /** Nazwa drużyny gracza z loginem (do zamiany na @login w tekście na X). */
    public static function teamFor(mixed $team = null, ?int $userId = null): ?string
    {
        $id = match (true) {
            $team instanceof SeasonTeam => $team->user_id,
            $team instanceof User => $team->getKey(),
            default => $userId,
        };

        return $id ? (self::teams()[(int) $id] ?? null) : null;
    }

    /**
     * Spis do oznaczeń po nazwie drużyny (2.4.165): grafiki z panelu, na których drużyna stoi samą nazwą (bez herbu,
     * np. „Pod prąd”, „Odznaki kolejki”, pary 1/8 finału), też oznaczają graczy. resources/js/x-mentions.js szuka
     * tych nazw w tekście grafiki. Tylko dla Admina (forViewer). Bez nazw krótszych niż 3 znaki i nazw klubu
     * oraz rywali Lecha z sezonu, które stoją na wielu grafikach i oznaczałyby gracza bez powodu.
     *
     * @return list<array{team: string, handle: string}>
     */
    public static function directory(): array
    {
        if (! self::forViewer()) {
            return [];
        }

        return once(function (): array {
            $skip = collect(['name', 'short_name', 'name_genitive', 'short_name_genitive', 'nickname', 'nickname_genitive'])
                ->map(fn (string $key) => mb_strtolower(trim((string) config('club.'.$key))))->filter();
            try {
                $season = Season::current();
                if ($season) {
                    $skip = $skip->merge(Matchday::query()->where('season_id', $season->id)->pluck('opponent')
                        ->map(fn ($name) => mb_strtolower(trim((string) $name)))->filter());
                }
            } catch (Throwable) {
                // Bez listy rywali spis dalej działa (pomija tylko nazwy klubu).
            }
            $skip = $skip->unique()->flip();
            $teams = self::teams();
            $out = [];
            foreach (self::map() as $id => $handle) {
                $team = trim((string) ($teams[$id] ?? ''));
                if (mb_strlen($team) >= 3 && ! $skip->has(mb_strtolower($team))) {
                    $out[] = ['team' => $team, 'handle' => $handle];
                }
            }

            return $out;
        });
    }

    /** Czy oglądający publikuje na X (tylko wtedy strona dostaje loginy). */
    public static function forViewer(): bool
    {
        return (bool) auth()->user()?->hasRole(RoleName::Admin->value);
    }

    /** Login gracza drużyny do atrybutu data-x-handle (null: bot, brak zgody, brak loginu albo zwykły oglądający). */
    public static function handleFor(mixed $team = null, ?int $userId = null): ?string
    {
        if (! self::forViewer()) {
            return null;
        }
        $id = match (true) {
            $team instanceof SeasonTeam => $team->user_id,
            $team instanceof User => $team->getKey(),
            default => $userId,
        };

        return $id ? (self::map()[(int) $id] ?? null) : null;
    }
}
