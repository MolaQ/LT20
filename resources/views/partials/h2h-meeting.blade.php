{{--
    Wiersz bilansu bezpośredniego (Rivals::headToHead, 13.12.2026): wynik, rezultat, sezon, kafelek rozgrywek w ich barwach
    (sparing w fioletowych barwach sparingów) i kolejka, w równych kolumnach.
    Parametry: $meeting, $formClasses.
--}}
<div class="grid grid-cols-[1.25rem_2.75rem_1.75rem_minmax(0,1fr)_auto] items-center gap-2 text-xs">
    <span class="{{ $formClasses[$meeting['outcome']] }} flex size-5 items-center justify-center rounded text-[10px] font-bold text-white">{{ __($meeting['outcome']) }}</span>
    <span class="font-semibold tabular-nums">{{ $meeting['score'] }}</span>
    <span class="text-ui-muted">{{ $meeting['season'] }}</span>
    <span class="comp-chip min-w-0 truncate justify-self-start rounded-md px-2 py-0.5 text-[11px] font-semibold" style="{{ \App\Support\CompetitionColors::style($meeting['color'] ?? 'league_1') }}" title="{{ $meeting['competition'] }}">{{ $meeting['competition'] }}</span>
    <span class="whitespace-nowrap text-end tabular-nums text-ui-muted">{{ __('MD :number', ['number' => $meeting['round']]) }}</span>
</div>
