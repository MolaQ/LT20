{{--
    Herb drużyny (App\Support\Crests, 09.12.2026): zespół z listy sezonu, gracz albo bot. Nic nie rysuje, gdy moduł herbów
    jest wyłączony. Poniżej 28 px bez symbolu (sam kształt i barwy), żeby w tabeli został czytelny.
--}}
@props(['team' => null, 'size' => 24, 'spec' => null])
@php
    $crestSpec = \App\Support\Crests::enabled() ? ($spec ?? \App\Support\Crests::of($team)) : null;
@endphp
@if ($crestSpec)
    <span {{ $attributes->class('inline-flex shrink-0 items-center justify-center') }} aria-hidden="true">{!! \App\Support\Crest::svg($crestSpec, (int) $size, (int) $size >= 28) !!}</span>
@endif
