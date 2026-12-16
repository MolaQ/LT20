{{--
    Zdjęcie w tle gabloty trofeów (16.12.2026, App\Models\CabinetBackdrop): obrazek na całą kartę (object-cover)
    kadrowany punktem ostrości, minimalna wysokość osobno na telefonie i od sm w górę, przyciemnienie od dołu,
    na telefonie opcjonalnie wersja pionowa. Treść (napis, puchary) leży nad zdjęciem; gdy jest jej więcej, karta rośnie.
    Użycie: <x-cabinet-backdrop :backdrop="$backdrop">…</x-cabinet-backdrop>
--}}
@props(['backdrop'])
@php
    /** @var \App\Models\CabinetBackdrop $backdrop */
    $cbAlpha = round($backdrop->overlay / 100, 2);
    $cbMobile = $backdrop->mobileUrl();
@endphp
<div {{ $attributes->class('relative isolate overflow-hidden rounded-2xl bg-zinc-900 text-white shadow-sm min-h-(--cb-m) sm:min-h-(--cb-d)') }}
    style="--cb-m: {{ $backdrop->height_mobile }}px; --cb-d: {{ $backdrop->height_desktop }}px">
    <picture class="absolute inset-0 -z-10">
        @if ($cbMobile)
            <source media="(max-width: 639px)" srcset="{{ $cbMobile }}">
        @endif
        <img src="{{ $backdrop->url() }}" alt="" loading="lazy" decoding="async" class="size-full object-cover"
            style="object-position: {{ $backdrop->focus_x }}% {{ $backdrop->focus_y }}%">
    </picture>
    <div class="absolute inset-0 -z-10" style="background: linear-gradient(to top, rgb(0 0 0 / {{ $cbAlpha }}), rgb(0 0 0 / {{ round($cbAlpha * 0.35, 2) }}))"></div>
    {{ $slot }}
</div>
