<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Ustawienia premium z panelu Wpłaty (23.12.2026): premium dla wszystkich i liczba dni premium na start.
 * Zapis w tabeli club_settings (bez migracji); przy starcie aplikacji (AppServiceProvider) zapisane wartości
 * nadpisują config('premium.*'), więc reszta kodu czyta je jak dotąd. Bez zapisu w panelu zostają wartości z .env
 * (PREMIUM_FREE, PREMIUM_WELCOME_DAYS).
 */
final class PremiumSettings
{
    public const FREE = 'premium_free';

    public const WELCOME_DAYS = 'premium_welcome_days';

    /** Najwięcej dni premium na start (rok). */
    public const MAX_WELCOME_DAYS = 365;

    private const CACHE = 'premium-settings';

    /** @return array<string, string> tylko wartości zapisane w panelu */
    public static function saved(): array
    {
        try {
            return Cache::rememberForever(self::CACHE, function () {
                if (! Schema::hasTable('club_settings')) {
                    return [];
                }

                return DB::table('club_settings')->whereIn('key', [self::FREE, self::WELCOME_DAYS])->pluck('value', 'key')
                    ->map(fn ($v) => (string) $v)->all();
            });
        } catch (Throwable) {
            return [];
        }
    }

    /** Nadpisuje config('premium.*') wartościami z panelu (start aplikacji). */
    public static function apply(): void
    {
        $saved = self::saved();

        if (isset($saved[self::FREE])) {
            config(['premium.free' => $saved[self::FREE] === '1']);
        }
        if (isset($saved[self::WELCOME_DAYS])) {
            config(['premium.welcome_days' => max(0, min((int) $saved[self::WELCOME_DAYS], self::MAX_WELCOME_DAYS))]);
        }
    }

    /** Zapis z panelu; od razu działa też w bieżącym żądaniu. */
    public static function save(bool $free, int $welcomeDays): void
    {
        $welcomeDays = max(0, min($welcomeDays, self::MAX_WELCOME_DAYS));
        $now = now();

        DB::table('club_settings')->upsert([
            ['key' => self::FREE, 'value' => $free ? '1' : '0', 'created_at' => $now, 'updated_at' => $now],
            ['key' => self::WELCOME_DAYS, 'value' => (string) $welcomeDays, 'created_at' => $now, 'updated_at' => $now],
        ], ['key'], ['value', 'updated_at']);

        Cache::forget(self::CACHE);
        config(['premium.free' => $free, 'premium.welcome_days' => $welcomeDays]);
    }
}
