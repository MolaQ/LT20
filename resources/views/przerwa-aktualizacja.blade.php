{{--
    Plansza na czas aktualizacji z panelu (narzedzia/instaluj-na-serwerze.sh: artisan down --render).
    Laravel zamienia ją w zwykły HTML w chwili włączenia przerwy, jeszcze na starym kodzie, i podaje ją
    z storage/framework/maintenance.php bez ładowania vendor. Dzięki temu żądanie w trakcie podmiany plików
    nie uruchamia aplikacji z w połowie skopiowanego vendor (błędy „Target class [translator] does not exist”,
    „During class fetch”). Dlatego wszystko w jednym pliku: style, kolory i logo (data URI) wpisane przy renderze,
    bez Vite, sesji, logowania, bazy i plików z public, które mogą być akurat podmieniane.

    Język (2.4.167): artisan down działa w konsoli, gdzie nie ma middleware języka, więc app()->getLocale() to „en”
    z config/app.php. Teksty bierzemy wprost w pierwszym języku klubu (config/club.locales), tak jak MatchRecap itp.
--}}
@php
    $locale = (string) (array_key_first(config('club.locales', [])) ?: 'pl');
    $t = fn (string $key, array $replace = []) => __($key, $replace, $locale);

    $colors = \App\Support\SiteColors::all();
    $color = fn (string $key, string $fallback) => \App\Support\SiteColors::isColor($colors[$key] ?? null) ? $colors[$key] : $fallback;
    $primary = $color('primary', '#0b4ea2');
    $barFrom = $color('bar_from', '#0b1f4d');
    $barTo = $color('bar_to', '#061331');
    $barInk = $color('bar_ink', '#ffffff');
    $deep = $color('deep', '#071228');
    $accent = $color('accent', '#f0c45a');

    // Logo jak w x-app-logo-icon (ze świąteczną czapką od 1 grudnia do 6 stycznia), wpisane w plik.
    $today = now();
    $christmas = $today->month === 12 || ($today->month === 1 && $today->day <= 6);
    $logo = null;
    foreach (array_filter([$christmas ? 'images/lechtyper-logo-swieta.png' : null, 'images/lechtyper-logo.png']) as $file) {
        $path = public_path($file);
        if (is_file($path) && ($bytes = @file_get_contents($path)) !== false) {
            $logo = 'data:image/png;base64,'.base64_encode($bytes);
            break;
        }
    }

    $game = \App\Support\ClubText::game();
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta http-equiv="refresh" content="30">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="{{ $deep }}">
    <title>{{ $t('Technical break') }} · {{ $game }}</title>
    @if ($logo)
        <link rel="icon" type="image/png" href="{{ $logo }}">
    @endif
    <style>
        :root {
            --primary: {{ $primary }}; --bar-from: {{ $barFrom }}; --bar-to: {{ $barTo }}; --bar-ink: {{ $barInk }}; --accent: {{ $accent }};
            --bg: #f3f5f9; --surface: #ffffff; --ink: #1c2433; --muted: #566173; --line: #dfe4ec; --track: #e9edf3;
            color-scheme: light dark;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --bg: color-mix(in srgb, {{ $deep }} 22%, #05070b); --surface: color-mix(in srgb, {{ $deep }} 30%, #0b0e15);
                --ink: #e8ecf4; --muted: #9aa4b6; --line: rgba(255, 255, 255, .08); --track: rgba(255, 255, 255, .08);
            }
        }
        * { box-sizing: border-box; }
        html, body { margin: 0; }
        body {
            min-height: 100vh; min-height: 100svh; display: flex; align-items: center; justify-content: center; padding: 20px;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            background: var(--bg); color: var(--ink); -webkit-font-smoothing: antialiased;
        }
        .karta {
            width: 100%; max-width: 30rem; border-radius: 24px; overflow: hidden; background: var(--surface);
            box-shadow: 0 1px 2px rgba(6, 19, 49, .06), 0 24px 48px -12px rgba(6, 19, 49, .28);
            border: 1px solid var(--line);
        }

        /* Baner jak .lech-banner na stronie: granat z belek i światło w barwie klubu, w tle linie boiska. */
        .baner {
            position: relative; isolation: isolate; overflow: hidden; text-align: center; color: var(--bar-ink);
            padding: 44px 28px 36px;
            background:
                radial-gradient(120% 140% at 0% 0%, color-mix(in srgb, var(--primary) 45%, transparent), transparent 60%),
                radial-gradient(90% 90% at 100% 100%, color-mix(in srgb, var(--primary) 22%, transparent), transparent 65%),
                linear-gradient(160deg, var(--bar-from), var(--bar-to) 60%, color-mix(in srgb, var(--bar-to) 40%, #000));
        }
        .boisko { position: absolute; inset: 0; z-index: -1; width: 100%; height: 100%; opacity: .1; }
        .logo { position: relative; width: 88px; height: 88px; margin: 0 auto 18px; display: grid; place-items: center; }
        .logo::before {
            content: ""; position: absolute; inset: 0; border-radius: 50%;
            background: radial-gradient(circle, color-mix(in srgb, var(--primary) 70%, transparent), transparent 70%);
            animation: puls 2.8s ease-in-out infinite;
        }
        .logo img { position: relative; width: 76px; height: 76px; object-fit: contain; filter: drop-shadow(0 6px 14px rgba(0, 0, 0, .35)); }
        .marka { font-size: 12px; font-weight: 700; letter-spacing: .16em; text-transform: uppercase; opacity: .7; }
        h1 { margin: 10px 0 10px; font-size: clamp(26px, 6vw, 32px); line-height: 1.15; font-weight: 800; letter-spacing: -.01em; }
        .baner p { margin: 0 auto; max-width: 24rem; font-size: 15px; line-height: 1.55; opacity: .85; }
        .tarcza {
            display: inline-flex; align-items: center; gap: 8px; margin-top: 20px; padding: 7px 14px; border-radius: 999px;
            font-size: 13px; font-weight: 600; background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .14);
        }
        .tarcza svg { width: 16px; height: 16px; color: var(--accent); flex: none; }

        .dol { padding: 26px 28px 28px; text-align: center; }
        .status { display: flex; align-items: center; justify-content: center; gap: 10px; font-size: 15px; font-weight: 600; }
        .kolo { width: 18px; height: 18px; border-radius: 50%; border: 2.5px solid var(--track); border-top-color: var(--primary); animation: obrot .9s linear infinite; }
        .pasek { position: relative; height: 6px; margin: 16px 0 14px; border-radius: 999px; background: var(--track); overflow: hidden; }
        .pasek span {
            position: absolute; top: 0; bottom: 0; left: -40%; width: 40%; border-radius: inherit;
            background: linear-gradient(90deg, transparent, var(--primary), color-mix(in srgb, var(--primary) 60%, #fff), var(--primary), transparent);
            animation: postep 1.6s ease-in-out infinite;
        }
        .info { margin: 0; font-size: 14px; line-height: 1.5; color: var(--muted); }
        .przycisk {
            display: inline-flex; align-items: center; gap: 8px; margin-top: 20px; padding: 11px 20px; border-radius: 12px;
            font: inherit; font-size: 14px; font-weight: 600; color: #fff; text-decoration: none; cursor: pointer; border: 0;
            background: var(--primary); box-shadow: 0 6px 16px -6px color-mix(in srgb, var(--primary) 80%, transparent);
            transition: transform .15s ease, filter .15s ease;
        }
        .przycisk:hover { filter: brightness(1.1); transform: translateY(-1px); }
        .przycisk svg { width: 16px; height: 16px; }
        .stopka { margin-top: 18px; font-size: 12px; color: var(--muted); opacity: .8; }

        @keyframes puls { 0%, 100% { transform: scale(.85); opacity: .55; } 50% { transform: scale(1.15); opacity: .9; } }
        @keyframes obrot { to { transform: rotate(360deg); } }
        @keyframes postep { 0% { left: -40%; } 100% { left: 100%; } }
        @media (prefers-reduced-motion: reduce) {
            .logo::before, .kolo, .pasek span { animation: none; }
            .pasek span { left: 0; width: 100%; opacity: .5; }
        }
        @media (max-width: 420px) {
            body { padding: 12px; }
            .baner { padding: 36px 20px 30px; }
            .dol { padding: 22px 20px 24px; }
        }
    </style>
</head>
<body>
    <main class="karta">
        <div class="baner">
            {{-- Linie boiska w tle (połowa, koło środkowe, pola karne). --}}
            <svg class="boisko" viewBox="0 0 480 300" preserveAspectRatio="xMidYMid slice" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <rect x="20" y="20" width="440" height="260" rx="4" />
                <line x1="240" y1="20" x2="240" y2="280" />
                <circle cx="240" cy="150" r="48" />
                <circle cx="240" cy="150" r="3" fill="currentColor" />
                <rect x="20" y="85" width="62" height="130" />
                <rect x="20" y="120" width="22" height="60" />
                <rect x="398" y="85" width="62" height="130" />
                <rect x="438" y="120" width="22" height="60" />
                <path d="M82 120 a40 40 0 0 1 0 60" />
                <path d="M398 120 a40 40 0 0 0 0 60" />
            </svg>

            @if ($logo)
                <div class="logo"><img src="{{ $logo }}" alt="{{ $game }}"></div>
            @endif
            <div class="marka">{{ $game }}</div>
            <h1>{{ $t('Technical break') }}</h1>
            <p>{{ $t('We are updating the site and adding new features.') }}</p>
            <div class="tarcza">
                <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 1.5c.2 0 .4.04.58.13l6 2.67c.4.18.67.58.67 1.03V9c0 4.34-2.8 7.6-6.94 9.43a.8.8 0 0 1-.62 0C5.55 16.6 2.75 13.34 2.75 9V5.33c0-.45.26-.85.67-1.03l6-2.67c.18-.09.38-.13.58-.13Zm3.53 6.28a.75.75 0 0 0-1.06-1.06L9 10.19 7.53 8.72a.75.75 0 0 0-1.06 1.06l2 2c.3.3.77.3 1.06 0l4-4Z" clip-rule="evenodd"/></svg>
                {{ $t('Your tips and results are safe.') }}
            </div>
        </div>

        <div class="dol">
            <div class="status"><span class="kolo" aria-hidden="true"></span>{{ $t('Installing the update…') }}</div>
            <div class="pasek" aria-hidden="true"><span></span></div>
            <p class="info">{{ $t('We will be back shortly.') }} <span id="odliczanie">{{ $t('This page refreshes itself.') }}</span></p>
            <a class="przycisk" href="" onclick="location.reload(); return false;">
                <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M15.31 11.42a5.5 5.5 0 0 1-9.2 2.47l-.3-.3h2.43a.75.75 0 0 0 0-1.5H4.47a.75.75 0 0 0-.75.75v3.77a.75.75 0 0 0 1.5 0v-2.24l.31.31a7 7 0 0 0 11.71-3.14.75.75 0 0 0-1.45-.39Zm1.23-7.04a.75.75 0 0 0-.75.75v2.24l-.31-.31A7 7 0 0 0 3.77 10.2a.75.75 0 1 0 1.45.39 5.5 5.5 0 0 1 9.2-2.47l.31.31h-2.43a.75.75 0 0 0 0 1.5h3.77a.75.75 0 0 0 .75-.75V5.13a.75.75 0 0 0-.75-.75Z" clip-rule="evenodd"/></svg>
                {{ $t('Refresh now') }}
            </a>
            <div class="stopka">{{ \App\Support\ClubText::domain() }}</div>
        </div>
    </main>
    <script>
        (() => {
            // Plansza wczytana w ramce (np. w oknie błędu na stronie panelu) nie przeładowuje się: przeładowanie
            // ramki wczytałoby w niej stronę, spod której przyszła odpowiedź, czyli cały panel w panelu.
            if (window.self !== window.top) { return; }
            const el = document.getElementById('odliczanie');
            const text = @json($t('Refreshing in :seconds s.'));
            let left = 30;
            const tick = () => { el.textContent = text.replace(':seconds', left); if (left-- <= 0) location.reload(); };
            tick();
            setInterval(tick, 1000);
        })();
    </script>
</body>
</html>
