{{--
    Skorupa aplikacji 2.0 (przebudowa): górny pasek, treść i dolny pasek nawigacji jak w aplikacji na telefon.
    Na komputerze (lg) dolny pasek zamienia się w menu w nagłówku, a treść dostaje szerszą kolumnę.
    legacy = stara strona publiczna: wyszukiwarka w nagłówku i wspólne okna (pojedynek, mecz Lecha). Strony nie używają już Flux (etap J).
--}}
@props(['title' => null, 'legacy' => false, 'aside' => null])

@php
    $user = auth()->user();
    $items = [
        ['key' => 'start', 'label' => __('Start'), 'href' => route('home'), 'active' => request()->routeIs('home')],
        ['key' => 'results', 'label' => __('Results'), 'href' => route('results'), 'active' => request()->routeIs('results')],
        ['key' => 'tip', 'label' => __('Make a tip'), 'href' => $user ? route('tips') : route('login'), 'active' => request()->routeIs('tips')],
        ['key' => 'club', 'label' => __('My club'), 'href' => $user ? route('team.show', $user) : route('login'), 'active' => request()->routeIs('team.show') && request()->route('user')?->is($user)],
        ['key' => 'more', 'label' => __('More'), 'href' => null, 'active' => false],
    ];
    // Kolejność zakładek dla przesuwania palcem (bez „Więcej”).
    $swipe = collect($items)->whereNotNull('href')->values();
    $current = $swipe->search(fn ($item) => $item['active']);
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    @include('partials.head')
    @include('partials.club-theme')
    <style>
        /* Przejścia między stronami skorupy (obie strony muszą to mieć, więc panel admina się nie zmienia). */
        @view-transition {
            navigation: auto;
        }

        [x-cloak] {
            display: none !important;
        }
    </style>
</head>

<body class="ui-shell min-h-dvh bg-ui-bg font-ui text-ui-ink antialiased" x-data>
    <x-maintenance-notice />

    {{-- Szkło (16.12.2026): mocniejsze rozmycie, a po przewinięciu delikatny cień oddzielający nagłówek od treści --}}
    <header class="sticky top-0 z-20 border-b border-transparent bg-ui-bg/75 backdrop-blur-xl backdrop-saturate-150 ui-glass transition-shadow lg:border-ui-line"
        x-data="{ scrolled: window.scrollY > 8 }" x-on:scroll.window.passive="scrolled = window.scrollY > 8" x-bind:class="scrolled && 'shadow-[0_8px_24px_-14px_rgb(0_0_0/0.25)] border-ui-line'">
        <div class="flex items-center gap-2.5 px-4 lg:px-10 pb-2 pt-[calc(1rem+env(safe-area-inset-top))] lg:pb-3 lg:pt-3">
            <a href="{{ route('home') }}" wire:navigate class="flex items-center gap-2.5">
                {{-- Mała kopia logo (public/images/…-96.webp, 4 KB zamiast 57 KB PNG), jeśli leży obok oryginału. --}}
                @php $logoSmall = preg_replace('/\.png$/', '-96.webp', (string) config('club.logo')); @endphp
                <img src="{{ asset($logoSmall !== config('club.logo') && is_file(public_path($logoSmall)) ? $logoSmall : config('club.logo')) }}" alt="{{ \App\Support\Seo::brand() }}" title="{{ \App\Support\Seo::brand() }}" width="32" height="32" class="size-8 object-contain">
                <span class="font-display text-lg font-bold tracking-tight">{{ config('club.brand.prefix') }}{{ config('club.brand.suffix') }}</span>
            </a>

            {{-- Komputer: te same pozycje co dolny pasek, w nagłówku. --}}
            <nav class="ms-6 hidden flex-1 items-center gap-1 lg:flex" aria-label="{{ __('Main menu') }}">
                @foreach ($items as $item)
                    @if ($item['href'])
                        @if ($item['key'] === 'tip')
                            {{-- „Typuj” wyróżnione jak środkowy przycisk na telefonie: pigułka w barwach klubu z ikoną --}}
                            <a href="{{ $item['href'] }}" wire:navigate @class([
                                'mx-1 inline-flex items-center gap-1.5 rounded-full bg-club px-4 py-1.5 text-sm font-bold text-club-ink shadow-md shadow-club/30 transition hover:-translate-y-px hover:shadow-lg hover:shadow-club/40 active:translate-y-0',
                                'ring-2 ring-club/40 ring-offset-2 ring-offset-ui-bg' => $item['active'],
                            ]) @if ($item['active']) aria-current="page" @endif>
                                <x-ui.icon name="tip" class="size-4" />{{ $item['label'] }}
                            </a>
                        @else
                            <a href="{{ $item['href'] }}" wire:navigate @class([
                                'rounded-lg px-3 py-1.5 text-sm font-semibold',
                                'bg-ui-raised text-ui-ink [view-transition-name:ui-top-pill]' => $item['active'],
                                'text-ui-muted hover:bg-ui-raised hover:text-ui-ink' => ! $item['active'],
                            ]) @if ($item['active']) aria-current="page" @endif>{{ $item['label'] }}</a>
                        @endif
                    @else
                        <button type="button" @click="$dispatch('ui-sheet', { name: 'more' })"
                            class="rounded-lg px-3 py-1.5 text-sm font-semibold text-ui-muted hover:bg-ui-raised hover:text-ui-ink">{{ $item['label'] }}</button>
                    @endif
                @endforeach
            </nav>
            <span class="flex-1 lg:hidden"></span>

            {{-- Wiadomości: koperta z licznikiem nieprzeczytanych rozmów z administratorem (App\Support\Messages) i z graczami
                 (App\Support\DirectMessages); same nowe od graczy otwierają od razu zakładkę „Gracze”. --}}
            @auth
                @php($unreadAdmin = \App\Support\Messages::unreadFor($user))
                @php($unreadPlayers = \App\Support\DirectMessages::unreadFor($user))
                @php($unreadMessages = $unreadAdmin + $unreadPlayers)
                <a href="{{ $unreadAdmin === 0 && $unreadPlayers > 0 ? route('messages', ['skrzynka' => 'gracze']) : route('messages') }}" wire:navigate
                    @class(['relative grid size-9 shrink-0 place-items-center rounded-full transition hover:bg-ui-raised hover:text-ui-ink', 'text-ui-ink' => $unreadMessages > 0, 'text-ui-muted' => $unreadMessages === 0])
                    aria-label="{{ $unreadMessages > 0 ? trans_choice(':count unread message|:count unread messages', $unreadMessages, ['count' => $unreadMessages]) : __('Messages') }}"
                    title="{{ __('Messages') }}">
                    <x-ui.icon name="envelope" class="size-5" />
                    @if ($unreadMessages > 0)
                        <span class="absolute -end-0.5 -top-0.5 grid min-w-4 place-items-center rounded-full bg-club px-1 text-[10px] font-bold leading-4 text-club-ink ring-2 ring-ui-bg">{{ $unreadMessages }}</span>
                    @endif
                </a>
            @endauth

            @if ($legacy)
                <livewire:pages::home.global-search />
            @endif
        </div>
    </header>

    {{-- Dymek poza <main>: main ma view-transition-name (osobny kontekst warstw), więc dymek chował się pod nagłówkiem. --}}
    <x-ui.toast />

    <div class="flex gap-7 2xl:gap-10 px-4 lg:px-10">
        <main class="flex min-w-0 flex-1 flex-col gap-3.5 pb-6 pt-1 lg:pb-8 lg:pt-6 [view-transition-name:ui-main]" wire:transition.navigate="ui-main"
            x-data="uiSwipeNav(@js($swipe->pluck('href')), @js($current === false ? -1 : $current))"
            @touchstart.passive="start($event)" @touchend="end($event)">
            {{ $slot }}
        </main>

        {{-- Komputer: kolumna z rywalami, newsami i premium (na telefonie jest w menu „Więcej”). --}}
        @if ($aside)
            <aside class="sticky top-20 hidden w-80 shrink-0 self-start pt-6 xl:block 2xl:w-96">{{ $aside }}</aside>
        @endif
    </div>

    {{-- Stopka na całą szerokość, pod treścią i prawą kolumną. --}}
    <x-public.footer />

    <div class="lg:hidden">
        <x-ui.bottom-nav :items="$items" />
    </div>
    <x-ui.more-sheet :extra="$aside" />
    <x-ui.confirm />
    @auth
        {{-- Jednorazowa informacja o oznaczeniach na X (14.12.2026) --}}
        <livewire:pages::home.x-notice />
        {{-- Wybór i losowanie rywala do sparingu z planszy składów i z „Twoich rozgrywek” (28.12.2026) --}}
        @if (\App\Support\Friendlies::on())
            <livewire:pages::home.friendly-picker />
        @endif
    @endauth

    @if ($legacy)
        {{-- Wspólne okna stron publicznych: pojedynek i mecz Lecha. --}}
        <livewire:pages::home.duel-modal />
        <livewire:pages::home.friendly-modal />
        <livewire:pages::home.lech-match-modal />
    @endif
</body>

</html>
