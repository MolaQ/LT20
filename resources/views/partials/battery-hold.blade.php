{{--
    Dymek po przytrzymaniu zawodnika (18.12.2026): nazwisko, bateria teraz i kolejne stany baterii z godziną osiągnięcia.
    Bez zdań: ikony baterii i daty. Parametry: $name, $battery (Support\Squad::battery).
--}}
<div class="mb-1 truncate font-semibold">{{ $name }}</div>
<div class="flex items-center gap-1.5"><x-battery :bars="$battery['bars']" /><span class="opacity-75">{{ __('now') }}</span></div>
@foreach (\App\Support\Squad::batterySchedule($battery) as $bars => $at)
    <div class="mt-0.5 flex items-center gap-1.5 tabular-nums"><x-battery :bars="$bars" />{{ \Illuminate\Support\Carbon::createFromTimestamp($at, config('app.timezone'))->translatedFormat('D d.m, H:i') }}</div>
@endforeach
