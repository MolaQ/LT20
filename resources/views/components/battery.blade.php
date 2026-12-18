{{--
    Bateria kondycji zawodnika (18.12.2026, zamiast plastra): bars 4 (niebieska, naładowany), 3 (zielona), 2 (żółta),
    1 (pomarańczowa, ostatnia kreska do wyboru), 0 (pusta, czerwony kontur: nie do wyboru), -1 (długie ładowanie:
    pusta, wyszarzona; bez krzyża i plastra).
    Dane z Support\Squad::battery (stan teraz) albo Squad::barsAtKickoff (stan w chwili gwizdka).
--}}
@props(['bars' => 4, 'title' => null])
@php
    $bars = max(-1, min(4, (int) $bars));
    $color = match ($bars) { 4 => '#2563eb', 3 => '#16a34a', 2 => '#eab308', 1 => '#f97316', 0 => '#dc2626', default => 'currentColor' };
@endphp
<svg viewBox="0 0 22 12" aria-hidden="{{ $title ? 'false' : 'true' }}" @if ($title) role="img" aria-label="{{ $title }}" @endif {{ $attributes->class(['h-3 w-[22px] shrink-0', 'opacity-35' => $bars < 0]) }}>
    @if ($title)<title>{{ $title }}</title>@endif
    {{-- Białe wnętrze i ciemny kontur (18.12.2026): kreski widać na każdym tle, także na kolorowych kafelkach składów --}}
    @if ($bars >= 0)
        <rect x="0.75" y="0.75" width="18" height="10.5" rx="2.5" fill="#fff" stroke="{{ $bars === 0 ? $color : '#3f3f46' }}" stroke-width="1.3" />
        <rect x="19.6" y="3.8" width="1.8" height="4.4" rx=".8" fill="{{ $bars === 0 ? $color : '#3f3f46' }}" />
    @else
        <rect x="0.75" y="0.75" width="18" height="10.5" rx="2.5" fill="none" stroke="currentColor" stroke-width="1.3" />
        <rect x="19.6" y="3.8" width="1.8" height="4.4" rx=".8" fill="currentColor" />
    @endif
    @for ($i = 0; $i < $bars; $i++)
        <rect x="{{ 2.4 + $i * 3.85 }}" y="2.4" width="3.15" height="7.2" rx=".8" fill="{{ $color }}" />
    @endfor
</svg>
