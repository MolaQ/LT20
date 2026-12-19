{{--
    Dymek po przytrzymaniu zawodnika (18.12.2026): nazwisko, bateria teraz i kolejne stany baterii z godziną osiągnięcia.
    Bez zdań: ikony baterii i daty. Parametry: $name, $battery (Support\Squad::battery).
--}}
<div class="mb-1 truncate font-semibold">{{ $name }}</div>
{{-- Kolumny (18.12.2026): bateria, dzień tygodnia, data, godzina zawsze w tych samych miejscach --}}
<div class="grid grid-cols-[auto_1.75rem_2.5rem_auto] items-center gap-x-1.5 gap-y-0.5 tabular-nums">
    <x-battery :bars="$battery['bars']" /><span class="col-span-3 opacity-75">{{ __('now') }}</span>
    @foreach (\App\Support\Squad::batterySchedule($battery) as $bars => $at)
        @php $d = \Illuminate\Support\Carbon::createFromTimestamp($at, config('app.timezone')); @endphp
        <x-battery :bars="$bars" /><span>{{ $d->translatedFormat('D') }}</span><span class="text-right">{{ $d->format('d.m') }}</span><span class="text-right">{{ $d->format('H:i') }}</span>
    @endforeach
</div>
