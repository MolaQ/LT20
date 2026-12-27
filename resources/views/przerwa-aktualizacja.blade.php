{{--
    Plansza na czas aktualizacji z panelu (narzedzia/instaluj-na-serwerze.sh: artisan down --render).
    Laravel zamienia ją w zwykły HTML w chwili włączenia przerwy, jeszcze na starym kodzie, i podaje ją
    z storage/framework/maintenance.php bez ładowania vendor. Dzięki temu żądanie w trakcie podmiany plików
    nie uruchamia aplikacji z w połowie skopiowanego vendor (błędy „Target class [translator] does not exist”,
    „During class fetch”). Dlatego tylko style w pliku: bez Vite, sesji, logowania i bazy.
--}}
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="refresh" content="30">
    <title>{{ __('Technical break') }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; box-sizing: border-box;
               font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: #f4f4f5; color: #3f3f46; }
        .karta { width: 100%; max-width: 32rem; border-radius: 16px; overflow: hidden; box-shadow: 0 20px 40px rgba(0, 0, 0, .15); }
        .gora { background: #1740b0; color: #fff; text-align: center; padding: 40px 24px; }
        .gora small { display: block; font-size: 12px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; opacity: .7; }
        .gora h1 { margin: 12px 0 8px; font-size: 24px; }
        .gora p { margin: 0; font-size: 14px; opacity: .85; }
        .dol { background: #fff; text-align: center; padding: 24px; font-size: 14px; color: #71717a; }
        @media (prefers-color-scheme: dark) { body { background: #09090b; } .dol { background: #18181b; color: #a1a1aa; } }
    </style>
</head>
<body>
    <div class="karta">
        <div class="gora">
            <small>{{ \App\Support\ClubText::game() }}</small>
            <h1>{{ __('Technical break') }}</h1>
            <p>{{ __('We are updating the site and adding new features. Your tips and results are safe.') }}</p>
        </div>
        <div class="dol">{{ __('We will be back shortly.') }}</div>
    </div>
</body>
</html>
