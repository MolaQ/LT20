<?php

/*
 * Konfiguracja klubu: jedna instalacja = jeden klub.
 * Wdrożenie dla innej drużyny zmienia tylko wartości w .env (i logo w public/images).
 */
// Nowy klub (CLUB_NEW_INSTALL=true): bez wartości Lecha, wszystko wpisuje kreator /instalacja i panel „Klub i marka”.
$lech = ! env('CLUB_NEW_INSTALL', false);

return [
    // Nowy klub (osobna instalacja, 10.12.2026): dane startowe bez konta admina, kadry Lecha i newsów.
    // Admina, nazwy i barwy ustawia kreator /instalacja (App\Support\Installer), kadrę i terminarz import w panelu.
    'new_install' => ! $lech,

    // Pełna nazwa klubu, np. „Lech Poznań”.
    'name' => env('CLUB_NAME', $lech ? 'Lech Poznań' : ''),

    // Krótka nazwa do wyników i tabel, np. „Lech”.
    'short_name' => env('CLUB_SHORT_NAME', $lech ? 'Lech' : ''),

    // Odmiana i przydomek (etap 3 i 4, 10.12.2026): znaczniki w tekstach, np. „Mecz :club_gen” (App\Support\ClubText).
    'name_genitive' => env('CLUB_NAME_GENITIVE', $lech ? 'Lecha Poznań' : ''),
    'short_name_genitive' => env('CLUB_SHORT_NAME_GENITIVE', $lech ? 'Lecha' : ''),
    'nickname' => env('CLUB_NICKNAME', $lech ? 'Kolejorz' : ''),
    'nickname_genitive' => env('CLUB_NICKNAME_GENITIVE', $lech ? 'Kolejorza' : ''),
    'slogan' => env('CLUB_SLOGAN', $lech ? 'Typuj Lecha. Buduj kadrę. Zdobywaj trofea.' : ''),
    // Opis gry pod nazwą w stopce strony (16.12.2026), zmieniany w panelu „Klub i marka”.
    'tagline' => env('CLUB_TAGLINE', $lech ? 'Gra typerska dla kibiców Lecha Poznań.' : ''),

    // Nazwa gry: pierwsza część (klub) i druga (wyróżniona), razem #LechTYPER.
    'brand' => [
        'prefix' => env('CLUB_BRAND_PREFIX', $lech ? '#Lech' : 'Typer'),
        'suffix' => env('CLUB_BRAND_SUFFIX', $lech ? 'TYPER' : ''),
    ],

    // Adres strony (10.12.2026): podawany w kreatorze /instalacja i w panelu „Klub i marka”, nadpisuje APP_URL
    // (linki w mailach, powiadomieniach, mapie strony i grafikach). Bez wpisu w panelu zostaje APP_URL.
    'site_url' => env('APP_URL', ''),

    // Logo gry (ścieżka w public).
    'logo' => env('CLUB_LOGO', 'images/lechtyper-logo.png'),

    // Ikona aplikacji (favicon, ekran telefonu) i obrazek do udostępniania linków 1200×630 (etap 3, 10.12.2026).
    // Puste icon = ikony z public (favicon.ico, images/icon-*.png).
    'icon' => env('CLUB_ICON'),
    'og_image' => env('CLUB_OG_IMAGE', 'images/og-default.jpg'),

    // Barwy motywu. primary = barwa klubu, deep = tło ciemnego motywu, accent = wyróżnienia (punkty, premium).
    'colors' => [
        'primary' => env('CLUB_COLOR_PRIMARY', '#0b4ea2'),
        'primary_dark' => env('CLUB_COLOR_PRIMARY_DARK', '#5b9bff'),
        'deep' => env('CLUB_COLOR_DEEP', '#071228'),
        'accent' => env('CLUB_COLOR_ACCENT', '#f0c45a'),
    ],

    // Konto na X (np. @LechTYPER): podpis w kartach X przy linkach do strony i w postach z przycisku „Opublikuj na X”.
    'x_handle' => env('CLUB_X_HANDLE'),

    // Profile w serwisach społecznościowych (SEO 09.12.2026): linki w stopce i „sameAs” w danych strukturalnych,
    // po których Google i audyty łączą profile ze stroną. Puste = nie pokazujemy. X bierze się z x_handle, gdy brak adresu.
    'socials' => [
        'facebook' => env('CLUB_FACEBOOK_URL'),
        'instagram' => env('CLUB_INSTAGRAM_URL'),
        'x' => env('CLUB_X_URL'),
        'youtube' => env('CLUB_YOUTUBE_URL'),
        'tiktok' => env('CLUB_TIKTOK_URL'),
        'linkedin' => env('CLUB_LINKEDIN_URL'),
        // Kanał na WhatsAppie (https://whatsapp.com/channel/…), 25.12.2026.
        'whatsapp' => env('CLUB_WHATSAPP_URL'),
    ],

    // Hashtag gry w postach na X.
    'hashtag' => env('CLUB_HASHTAG', 'LechTYPER'),

    // Języki serwisu. Pierwszy z listy jest domyślny dla gości bez pasującego języka przeglądarki.
    'locales' => ['pl' => 'Polski', 'en' => 'English'],
];
