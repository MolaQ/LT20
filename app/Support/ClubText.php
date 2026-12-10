<?php

namespace App\Support;

/**
 * Nazwy klubu i gry w tekstach strony (etap 4 projektu „Typer dla każdego klubu”, 10.12.2026). Tłumaczenia w lang/pl.json
 * nie mają wpisanego klubu, tylko znaczniki, które App\Translation\ClubTranslator wypełnia przy każdym __():
 *
 *   :club           krótka nazwa (Lech)               :club_gen       jej dopełniacz (Lecha)
 *   :club_full      pełna nazwa (Lech Poznań)         :club_full_gen  jej dopełniacz (Lecha Poznań)
 *   :nickname       przydomek (Kolejorz)              :nickname_gen   jego dopełniacz (Kolejorza)
 *   :game_name      nazwa gry (#LechTYPER)            :game_domain    domena (lechtyper.pl)
 *
 * Wartości pochodzą z config/club.php, nadpisanego w panelu „Klub i marka” (App\Support\ClubSettings).
 * Znacznik podany wprost w __() wygrywa (np. :club z innym znaczeniem w starszych tekstach).
 */
final class ClubText
{
    /** @return array<string, string> */
    public static function replacements(): array
    {
        return [
            'club' => self::value('short_name'),
            'club_gen' => self::value('short_name_genitive', 'short_name'),
            'club_full' => self::value('name'),
            'club_full_gen' => self::value('name_genitive', 'name'),
            'nickname' => self::value('nickname', 'short_name'),
            'nickname_gen' => self::value('nickname_genitive', 'short_name_genitive'),
            'game_name' => self::game(),
            'game_domain' => self::domain(),
        ];
    }

    /** Nazwa gry z marki, np. #LechTYPER. */
    public static function game(): string
    {
        return self::value('brand.prefix').self::value('brand.suffix');
    }

    /** Domena strony z APP_URL bez „www.”, np. lechtyper.pl. */
    public static function domain(): string
    {
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);

        return (string) preg_replace('/^www\./', '', $host);
    }

    private static function value(string $key, ?string $fallback = null): string
    {
        $value = config('club.'.$key);
        if ((! is_string($value) || trim($value) === '') && $fallback !== null) {
            return self::value($fallback);
        }

        return is_string($value) ? trim($value) : '';
    }
}
