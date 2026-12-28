<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />

{{-- Tytuł 30–60 znaków z nazwą serwisu bez „#” (Seo::title, SEO 09.12.2026) --}}
<title>{{ \App\Support\Seo::title($title ?? null) }}</title>

{{-- Wyszukiwarki i podgląd linków (X, Facebook, WhatsApp): opis i obrazek z App\Support\Seo. --}}
@php
    $seo = \App\Support\Seo::current();
    $seoTitle = \App\Support\Seo::title($title ?? null);
    $seoDescription = \App\Support\Seo::describe($title ?? null);
    $noindex = $seo['noindex'] || request()->is('panel', 'panel/*', 'settings', 'settings/*', 'login', 'register', 'forgot-password', 'reset-password/*', 'email/*', 'user/*', 'partner/*',
        'tips', 'tips/*', 'my-stats', 'sparingi', 'sparing/*', 'wiadomosci', 'offline');
@endphp
<meta name="description" content="{{ $seoDescription }}">
{{-- Weryfikacja w Google Search Console i Bing (kody z .env, config/services.php). --}}
@if (request()->routeIs('home'))
    @if (filled(config('services.search_verification.google')))
        <meta name="google-site-verification" content="{{ config('services.search_verification.google') }}">
    @endif
    @if (filled(config('services.search_verification.bing')))
        <meta name="msvalidate.01" content="{{ config('services.search_verification.bing') }}">
    @endif
@endif
@if ($noindex)
    <meta name="robots" content="noindex, nofollow">
@else
    <link rel="canonical" href="{{ url()->current() }}">
@endif
<meta property="og:type" content="{{ $seo['type'] }}">
<meta property="og:site_name" content="{{ \App\Support\Seo::brand() }}">
<meta property="og:locale" content="{{ app()->getLocale() === 'pl' ? 'pl_PL' : 'en_GB' }}">
<meta property="og:title" content="{{ $seoTitle }}">
<meta property="og:description" content="{{ $seoDescription }}">
<meta property="og:url" content="{{ url()->current() }}">
<meta property="og:image" content="{{ $seo['image'] }}">
<meta property="og:image:alt" content="{{ $seoTitle }}">
@if ($seo['image_size'])
    {{-- Wymiary obrazka domyślnego (public/images/og-default.jpg albo z panelu, przycięty do 1200×630) i rysowanych na serwerze: Facebook pokaże podgląd już przy pierwszym udostępnieniu. --}}
    <meta property="og:image:width" content="{{ $seo['image_size'][0] }}">
    <meta property="og:image:height" content="{{ $seo['image_size'][1] }}">
@endif
@if ($seo['published'])
    <meta property="article:published_time" content="{{ $seo['published']->toIso8601String() }}">
@endif
@if ($seo['modified'])
    <meta property="article:modified_time" content="{{ $seo['modified']->toIso8601String() }}">
@endif
<meta name="twitter:card" content="summary_large_image">
@if (filled(config('club.x_handle')))
    <meta name="twitter:site" content="{{ config('club.x_handle') }}">
@endif
<meta name="twitter:title" content="{{ $seoTitle }}">
<meta name="twitter:description" content="{{ $seoDescription }}">
<meta name="twitter:image" content="{{ $seo['image'] }}">

@unless ($noindex)
    {{-- Dane strukturalne dla Google (App\Support\Seo::jsonLd): serwis, wydawca i opis strony. --}}
    <script type="application/ld+json">{!! \App\Support\Seo::jsonLd() !!}</script>
@endunless

{{-- Ikona z panelu „Klub i marka” (kwadratowy PNG 512×512) albo domyślne pliki z public. --}}
@if (filled(config('club.icon')))
    <link rel="icon" type="image/png" href="{{ asset(config('club.icon')) }}">
    <link rel="apple-touch-icon" href="{{ asset(config('club.icon')) }}">
@else
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
@endif

@vite(['resources/css/app.css', 'resources/js/app.js'])
{{-- Barwy fany Niebieskiego proporca z panelu (App\Support\Pennant, 27.12.2026): krata w tle meczu o proporzec --}}
@if (\App\Support\Pennant::enabled())
    <style>:root { {{ \App\Support\Pennant::cssVars() }} }</style>
@endif
{{-- Oznaczenia graczy na X po nazwie drużyny (2.4.165, App\Support\XAccounts::directory): tylko dla Admina, czyta resources/js/x-mentions.js --}}
@if (\App\Support\XAccounts::forViewer() && ($xDirectory = \App\Support\XAccounts::directory()) !== [])
    <script type="application/json" id="x-handles">@json($xDirectory)</script>
@endif
{{-- Motyw przed pierwszym malowaniem (bez mrugnięcia): zapisany wybór albo ustawienie telefonu, ten sam klucz co w app.js. --}}
<script>
    (() => {
        const apply = () => {
            let mode = 'system';
            try { mode = localStorage.getItem('flux.appearance') ?? 'system'; } catch (e) {}
            const dark = mode === 'dark' || (mode !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches);
            document.documentElement.classList.toggle('dark', dark);
        };
        apply();
        document.addEventListener('livewire:navigated', apply);
    })();
</script>
