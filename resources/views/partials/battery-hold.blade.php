{{--
    Dymek po przytrzymaniu zawodnika (18.12.2026): nazwisko, bateria teraz i kolejne stany baterii z godziną osiągnięcia.
    23.12.2026: nagłówek wyśrodkowany (nazwisko, bateria i nazwa stanu), kolejne kreski w równych kolumnach, przy pełnej
    kondycji jedno zdanie. Pasek czasu do zamknięcia dokłada Alpine holdTip (kolor z data-color).
    Parametry: $name, $battery (Support\Squad::battery).
--}}
@php $schedule = \App\Support\Squad::batterySchedule($battery); @endphp
<div class="px-3.5 pb-2 pt-2.5 text-center">
    <div class="truncate text-sm font-extrabold">{{ $name }}</div>
    <div class="mt-1 flex items-center justify-center gap-1.5 font-bold">
        <x-battery :bars="$battery['bars']" style="height: 16px; width: 29px" />{{ __('Fitness') }}: {{ \App\Support\Squad::fitnessName($battery['bars']) }}
    </div>
</div>
@if ($schedule === [])
    <div class="px-3.5 pb-3 text-center opacity-75">{{ __('Ready to play, fully recovered.') }}</div>
@else
    {{-- Kolumny (18.12.2026): bateria, dzień tygodnia z datą, godzina zawsze w tych samych miejscach --}}
    <div class="grid grid-cols-[auto_1fr_auto] items-center gap-x-2.5 gap-y-1 px-3.5 pb-3 tabular-nums">
        @foreach ($schedule as $bars => $at)
            @php $d = \Illuminate\Support\Carbon::createFromTimestamp($at, config('app.timezone')); @endphp
            <x-battery :bars="$bars" /><span class="opacity-60">{{ $d->translatedFormat('D') }} {{ $d->format('d.m') }}</span><span class="text-right font-bold">{{ $d->format('H:i') }}</span>
        @endforeach
    </div>
@endif
