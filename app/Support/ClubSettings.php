<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Ustawienia klubu z panelu „Klub i marka” (10.12.2026, etap 3 projektu „Typer dla każdego klubu”): nazwa, odmiana,
 * przydomek, marka gry, hasło, logo, ikona aplikacji, obrazek do udostępniania i profile społecznościowe. Zapis w tabeli club_settings; przy starcie aplikacji
 * (AppServiceProvider) wartości nadpisują config('club.*'), więc cała strona czyta je jak dotąd z config/club.php.
 * Puste pole = wartość domyślna z config/club.php (.env). Kolory są w osobnym panelu (App\Support\SiteColors).
 */
final class ClubSettings
{
    /** Klucz pola => [grupa, typ: text|url|image, maks. długość, ścieżka w config('club.*')]. */
    public const FIELDS = [
        'name' => ['club', 'text', 60, 'name'],
        'name_genitive' => ['club', 'text', 60, 'name_genitive'],
        'short_name' => ['club', 'text', 30, 'short_name'],
        'short_name_genitive' => ['club', 'text', 30, 'short_name_genitive'],
        'nickname' => ['club', 'text', 30, 'nickname'],
        'nickname_genitive' => ['club', 'text', 30, 'nickname_genitive'],
        'brand_prefix' => ['brand', 'text', 20, 'brand.prefix'],
        'brand_suffix' => ['brand', 'text', 20, 'brand.suffix'],
        'slogan' => ['brand', 'text', 120, 'slogan'],
        'tagline' => ['brand', 'text', 160, 'tagline'],
        'hashtag' => ['brand', 'text', 30, 'hashtag'],
        'site_url' => ['brand', 'url', 255, 'site_url'],
        'logo' => ['brand', 'image', 0, 'logo'],
        'icon' => ['brand', 'image', 0, 'icon'],
        'og_image' => ['brand', 'image', 0, 'og_image'],
        'social_facebook' => ['socials', 'url', 255, 'socials.facebook'],
        'social_instagram' => ['socials', 'url', 255, 'socials.instagram'],
        'social_x' => ['socials', 'url', 255, 'socials.x'],
        'social_youtube' => ['socials', 'url', 255, 'socials.youtube'],
        'social_tiktok' => ['socials', 'url', 255, 'socials.tiktok'],
        'social_linkedin' => ['socials', 'url', 255, 'socials.linkedin'],
        // Kanał gry na WhatsAppie (25.12.2026): link w stopce, karta „Obserwuj kanał” i kolejka wpisów (App\Support\WhatsAppQueue).
        'social_whatsapp' => ['socials', 'url', 255, 'socials.whatsapp'],
    ];

    /** Katalog obrazków (logo, ikona, obrazek do udostępniania) na dysku public. */
    public const LOGO_DIR = 'club';

    private const CACHE = 'club-settings';

    /** @var array<string, string>|null wartości domyślne z config/club.php sprzed nadpisania */
    private static ?array $defaults = null;

    /** @return array<string, string> nazwy pól do panelu */
    public static function labels(): array
    {
        return [
            'name' => __('Club name'),
            'name_genitive' => __('Club name in the genitive'),
            'short_name' => __('Short name'),
            'short_name_genitive' => __('Short name in the genitive'),
            'nickname' => __('Nickname'),
            'nickname_genitive' => __('Nickname in the genitive'),
            'brand_prefix' => __('Game name: prefix'),
            'brand_suffix' => __('Game name: suffix'),
            'slogan' => __('Slogan'),
            'tagline' => __('Description under the game name (footer)'),
            'hashtag' => __('Hashtag'),
            'site_url' => __('Site address'),
            'logo' => __('Game logo'),
            'icon' => __('App icon'),
            'og_image' => __('Link preview image'),
            'social_facebook' => 'Facebook',
            'social_instagram' => 'Instagram',
            'social_x' => 'X',
            'social_youtube' => 'YouTube',
            'social_tiktok' => 'TikTok',
            'social_linkedin' => 'LinkedIn',
            'social_whatsapp' => __('WhatsApp channel'),
        ];
    }

    /** @return array<string, string> tylko wartości zapisane w panelu */
    public static function saved(): array
    {
        // Bez bazy (np. strona błędu, instalacja przed migracją) zostają wartości z config/club.php.
        try {
            return Cache::rememberForever(self::CACHE, function () {
                if (! Schema::hasTable('club_settings')) {
                    return [];
                }

                return DB::table('club_settings')->pluck('value', 'key')
                    ->filter(fn ($v, $k) => isset(self::FIELDS[$k]) && is_string($v) && trim($v) !== '')
                    ->map(fn ($v) => trim((string) $v))->all();
            });
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<string, string> wartości domyślne (config/club.php i .env) */
    public static function defaults(): array
    {
        if (self::$defaults === null) {
            self::$defaults = [];
            foreach (self::FIELDS as $key => [, , , $path]) {
                self::$defaults[$key] = (string) config('club.'.$path, '');
            }
        }

        return self::$defaults;
    }

    /** @return array<string, string> wartości aktualne: zapisane albo domyślne */
    public static function all(): array
    {
        return array_merge(self::defaults(), self::saved());
    }

    /** Nadpisuje config('club.*') wartościami z panelu (start aplikacji). */
    public static function apply(): void
    {
        $saved = self::saved();
        if ($saved === []) {
            return;
        }
        self::defaults();
        foreach ($saved as $key => $value) {
            config(['club.'.self::FIELDS[$key][3] => self::FIELDS[$key][1] === 'image' ? 'storage/'.$value : $value]);
        }
        // Adres strony z kreatora albo panelu zamiast APP_URL: linki w mailach, powiadomieniach i zadaniach z crona.
        if (isset($saved['site_url'])) {
            $url = rtrim($saved['site_url'], '/');
            config(['app.url' => $url]);
            if (app()->runningInConsole()) {
                URL::forceRootUrl($url);
            }
        }
        // Nazwa gry (tytuły stron, maile) idzie za marką z panelu.
        if (isset($saved['brand_prefix']) || isset($saved['brand_suffix'])) {
            config(['app.name' => config('club.brand.prefix').config('club.brand.suffix')]);
        }
    }

    /**
     * Zapis z panelu: puste pole i wartość równa domyślnej nie są przechowywane. Obrazki zapisuje osobno storeImage().
     *
     * @param  array<string, mixed>  $values
     */
    public static function save(array $values): void
    {
        $defaults = self::defaults();
        $keep = array_intersect_key(self::saved(), self::images());
        $now = now();
        $rows = [];
        foreach (self::FIELDS as $key => [, $type]) {
            if ($type === 'image') {
                continue;
            }
            $value = trim((string) ($values[$key] ?? ''));
            if ($value !== '' && $value !== $defaults[$key]) {
                $rows[] = ['key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        foreach ($keep as $key => $value) {
            $rows[] = ['key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now];
        }

        DB::transaction(function () use ($rows) {
            // Tylko pola panelu: inne wiersze tabeli (np. XAccounts::SETTING, 23.12.2026) zostają.
            DB::table('club_settings')->whereIn('key', array_keys(self::FIELDS))->delete();
            if ($rows !== []) {
                DB::table('club_settings')->insert($rows);
            }
        });
        self::flush();
    }

    /** @return array<string, true> pola obrazków (logo, icon, og_image) */
    public static function images(): array
    {
        return array_fill_keys(array_keys(array_filter(self::FIELDS, fn ($field) => $field[1] === 'image')), true);
    }

    /** Nowy obrazek (ścieżka na dysku public, np. club/abc.png) albo null = powrót do domyślnego. */
    public static function storeImage(string $key, ?string $path): void
    {
        abort_unless(isset(self::images()[$key]), 422);
        $old = self::saved()[$key] ?? null;
        if ($path === null) {
            DB::table('club_settings')->where('key', $key)->delete();
        } else {
            DB::table('club_settings')->upsert([['key' => $key, 'value' => $path, 'created_at' => now(), 'updated_at' => now()]], ['key'], ['value', 'updated_at']);
        }
        if ($old !== null && $old !== $path) {
            Storage::disk('public')->delete($old);
        }
        self::flush();
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE);
    }
}
