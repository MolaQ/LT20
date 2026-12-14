{{--
    Herb drużyny (App\Support\Crests, 09.12.2026): zespół z listy sezonu, gracz albo bot (team), sam herb (spec)
    albo id gracza z zestawień na tablicach (user-id, bot). Nic nie rysuje, gdy moduł herbów jest wyłączony.
    Symbol rysujemy w każdym rozmiarze, także w tabelach (płaskie symbole są czytelne od 16 px, 10.12.2026).
--}}
@props(['team' => null, 'size' => 24, 'spec' => null, 'userId' => null, 'bot' => false])
@php
    $crestSpec = null;
    if (\App\Support\Crests::enabled()) {
        $crestSpec = $spec ?? ($team !== null ? \App\Support\Crests::of($team) : \App\Support\Crests::ofUser($userId ? (int) $userId : null, (bool) $bot));
    }
@endphp
@php
    // Login gracza na X dla kolejki publikacji (App\Support\XAccounts, 14.12.2026): tylko Admin, tylko gracze ze zgodą.
    $xHandle = $bot ? null : \App\Support\XAccounts::handleFor($team, $userId ? (int) $userId : null);
    $xTeam = $xHandle ? \App\Support\XAccounts::teamFor($team, $userId ? (int) $userId : null) : null;
@endphp
@if ($crestSpec)
    <span {{ $attributes->class('inline-flex shrink-0 items-center justify-center') }} aria-hidden="true" @if ($xHandle) data-x-handle="{{ $xHandle }}" data-x-team="{{ $xTeam }}" @endif>{!! \App\Support\Crest::svg($crestSpec, (int) $size) !!}</span>
@elseif ($xHandle)
    <span hidden data-x-handle="{{ $xHandle }}" data-x-team="{{ $xTeam }}"></span>
@endif
