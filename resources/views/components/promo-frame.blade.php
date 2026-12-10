{{--
    Rama grafiki promocyjnej (Promocja → Grafiki promocyjne, 09.12.2026): pasy na granatowo-niebieskim tle, znak gry
    u góry, nagłówek (slot title), treść (slot domyślny) i stopka z adresem i hashtagiem. Układ zależy od formatu `fmt`
    ze strony (Alpine): w pionie dla 1:1, 4:5 i 9:16, a dla 1.91:1 (wide) nagłówek po lewej i treść po prawej.
    Elementy z [data-wide-hide] znikają w formacie wide, z [data-tall-only] pokazują się tylko w 4:5 i 9:16.
    Użycie: <x-promo-frame tag="Jak grać"><x-slot:title>Jeden typ. Cztery rozgrywki.</x-slot:title> … </x-promo-frame>
--}}
@props(['tag' => null, 'cta' => null])

@php
    $site = parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name');
    $hashtag = config('club.hashtag') ? '#' . config('club.hashtag') : '';
@endphp

<div class="promo absolute inset-0 flex flex-col p-5" :class="'promo-' + fmt">
    <div class="relative flex items-center justify-between gap-2">
        <span class="flex items-center gap-1.5">
            <x-app-logo-icon class="size-7 shrink-0 drop-shadow" />
            <span class="text-base font-black tracking-tight">{{ config('club.brand.prefix') }}<span class=\"font-light text-blue-300\">{{ config('club.brand.suffix') }}</span></span>
        </span>
        @if (filled($tag))
            <span class="promo-tag">{{ $tag }}</span>
        @endif
    </div>

    <div class="promo-body relative flex min-h-0 flex-1 flex-col justify-center gap-4">
        <div class="promo-title pg-poster">{{ $title }}</div>
        <div {{ $attributes->class('promo-visual relative flex min-h-0 flex-col justify-center') }}>
            {{ $slot }}
        </div>
    </div>

    <div class="relative flex items-center justify-between gap-2">
        <span class="promo-cta">{{ $site }} · {{ $cta ?? __('Play for free') }}</span>
        <span class="text-[10px] font-bold tracking-wide text-white/70">{{ $hashtag }}</span>
    </div>
</div>
