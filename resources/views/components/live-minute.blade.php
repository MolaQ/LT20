{{--
    Minuta meczu na żywo (08.12.2026, App\Support\LiveScore::clock): liczy przeglądarka co 15 sekund, więc napis idzie
    z zegarem bez odświeżania strony (podmienia się tylko tekst, nic nie miga). W przerwie i po meczu nic nie pokazuje.
    Props: matchday, prefix (np. „ · ”).
--}}
@props(['matchday', 'prefix' => ''])
@php
    $clock = \App\Support\LiveScore::clock($matchday);
@endphp
@if ($clock)
    <span {{ $attributes->class(['tabular-nums']) }} wire:key="live-minute-{{ $clock['from'] }}-{{ $clock['base'] }}"
        x-data="liveMinute({{ $clock['from'] }}, {{ $clock['base'] }}, {{ $clock['cap'] }}, @js($prefix))" x-text="label">{{ $prefix }}{{ \App\Support\LiveScore::minuteLabel($matchday) }}</span>
@endif
