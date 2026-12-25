<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Przelewy24 (etap 15). Dane z panelu P24: ID sprzedawcy, ID punktu (zwykle to samo), klucz CRC
    // i klucz do raportów (API). P24_SANDBOX=true kieruje płatności do środowiska testowego.
    'przelewy24' => [
        'merchant_id' => (int) env('P24_MERCHANT_ID', 0),
        'pos_id' => (int) env('P24_POS_ID', env('P24_MERCHANT_ID', 0)),
        'crc' => env('P24_CRC'),
        'api_key' => env('P24_API_KEY'),
        'sandbox' => (bool) env('P24_SANDBOX', true),
    ],

    // Strona gry na Facebooku (App\Support\Facebook): aplikacja z Meta for Developers (ID i klucz tajny).
    // Admin podłącza stronę w panelu (Promocja → Facebook); bez tych kluczy przycisk „Połącz” jest nieaktywny.
    'facebook' => [
        'app_id' => env('FACEBOOK_APP_ID'),
        'app_secret' => env('FACEBOOK_APP_SECRET'),
        'graph_version' => env('FACEBOOK_GRAPH_VERSION', 'v23.0'),
    ],

    // Threads gry (App\Support\Threads, 15.12.2026): ta sama aplikacja Meta z dodanym przypadkiem użycia „Threads API”,
    // ale z osobnym „Threads App ID” i kluczem (Przypadki użycia → Threads API → Ustawienia). Bez nich przycisk jest nieaktywny.
    'threads' => [
        'app_id' => env('THREADS_APP_ID'),
        'app_secret' => env('THREADS_APP_SECRET'),
    ],

    // buycoffee.to: adres profilu twórcy (np. https://buycoffee.to/lechtyper). Wpłaty stamtąd admin wpisuje
    // ręcznie w panelu (Wpłaty), a premium nalicza się według cennika. Pusty adres ukrywa przycisk.
    'buycoffee' => [
        'url' => env('BUYCOFFEE_URL'),
    ],

    // Weryfikacja strony w Google Search Console i Bing Webmaster Tools: sam kod z metatagu (content="…").
    // partials/head wypisuje metatag tylko na stronie głównej, gdy kod jest wpisany.
    'search_verification' => [
        'google' => env('GOOGLE_SITE_VERIFICATION'),
        'bing' => env('BING_SITE_VERIFICATION'),
    ],

    // Logowanie i rejestracja przez Google i X (Laravel Socialite, App\Support\SocialLogin, 25.12.2026). Przycisk
    // pokazuje się dopiero z wpisaną parą kluczy i po włączeniu modułu „Logowanie przez Google” / „Logowanie przez X”
    // (każde logowanie przez X to płatny odczyt API). Adresy zwrotne: /auth/google/callback i /auth/x/callback.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => '/auth/google/callback',
    ],

    'x' => [
        'client_id' => env('X_CLIENT_ID'),
        'client_secret' => env('X_CLIENT_SECRET'),
        'redirect' => '/auth/x/callback',
        // false: bez zakresu users.email (gdy aplikacja w X nie ma włączonego pobierania e-maila, X odrzuca logowanie).
        'email' => (bool) env('X_REQUEST_EMAIL', true),
    ],

];
