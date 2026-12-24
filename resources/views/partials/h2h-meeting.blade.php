{{--
    Wiersz bilansu bezpośredniego (Rivals::headToHead, 13.12.2026): wynik, rezultat, sezon, kafelek rozgrywek w ich barwach
    (sparing w fioletowych barwach sparingów) i kolejka, w równych kolumnach.
    2.4.131: stałe szerokości kolumn, więc w każdym wierszu stoją tak samo: wynik mieści dopisek po karnych („12:10 (k.)”),
    kafelek rozgrywek zajmuje całą swoją kolumnę z nazwą na środku (zbyt długa nazwa ucięta, pełna w dymku).
    Parametry: $meeting, $formClasses.
--}}
<div class="grid grid-cols-[1.25rem_4rem_1.5rem_minmax(0,1fr)_2.25rem] items-center gap-2 text-xs">
    <span class="{{ $formClasses[$meeting['outcome']] }} flex size-5 items-center justify-center rounded text-[10px] font-bold text-white">{{ __($meeting['outcome']) }}</span>
    <span class="whitespace-nowrap font-semibold tabular-nums">{{ $meeting['score'] }}</span>
    <span class="truncate text-center text-ui-muted">{{ $meeting['season'] }}</span>
    <span class="comp-chip block min-w-0 truncate rounded-md px-2 py-0.5 text-center text-[11px] font-semibold" style="{{ \App\Support\CompetitionColors::style($meeting['color'] ?? 'league_1') }}" title="{{ $meeting['competition'] }}">{{ $meeting['competition'] }}</span>
    <span class="whitespace-nowrap text-end tabular-nums text-ui-muted">{{ __('MD :number', ['number' => $meeting['round']]) }}</span>
</div>
