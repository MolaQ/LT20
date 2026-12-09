{{--
    Herb drużyny (App\Support\Crests, 09.12.2026): zespół z listy sezonu, gracz albo bot (team), sam herb (spec)
    albo id gracza z zestawień na tablicach (user-id, bot). Nic nie rysuje, gdy moduł herbów jest wyłączony.
    Poniżej 28 px bez symbolu (sam kształt i barwy), żeby w tabeli został czytelny.
--}}
@props(['team' => null, 'size' => 24, 'spec' => null, 'userId' => null, 'bot' => false])
@php
    $crestSpec = null;
    if (\App\Support\Crests::enabled()) {
        $crestSpec = $spec ?? ($team !== null ? \App\Support\Crests::of($team) : \App\Support\Crests::ofUser($userId ? (int) $userId : null, (bool) $bot));
    }
@endphp
@if ($crestSpec)
    <span {{ $attributes->class('inline-flex shrink-0 items-center justify-center') }} aria-hidden="true">{!! \App\Support\Crest::svg($crestSpec, (int) $size, (int) $size >= 28) !!}</span>
@endif
