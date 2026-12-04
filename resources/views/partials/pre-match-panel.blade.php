{{--
    Szanse na zwycięstwo przed pierwszym gwizdkiem (App\Support\PreMatch): jedna mała, subtelna linijka z procentami,
    tylko jako smaczek. Parametry: $panel.
--}}
@php
    [$mine, $rival, $odds] = [$panel['mine'], $panel['rival'], $panel['odds']];
@endphp
<p class="text-center text-xs text-ui-muted">
    {{ __('Chances to win') }}:
    <span class="tabular-nums">{{ $mine['name'] }} {{ $odds['win'] }}%</span>
    ·
    <span class="tabular-nums">{{ $rival['name'] }} {{ $odds['loss'] }}%</span>
</p>
