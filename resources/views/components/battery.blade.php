{{--
    Bateria kondycji zawodnika (18.12.2026, zamiast plastra i czerwonego krzyża): level 0-100 (stan teraz),
    tone: full (zielona, wypoczęty), tired (żółta, zmęczony w chwili gwizdka: może grać, regeneracja po meczu dłuższa),
    empty (czerwona, odpoczywa, nie może grać). Dane z Support\Squad::battery.
--}}
@props(['level' => 100, 'tone' => 'full', 'title' => null])
@php
    $fill = match ($tone) { 'tired' => '#d97706', 'empty' => '#dc2626', default => '#16a34a' };
    $width = max($tone === 'full' ? 15 : 1.5, round(15 * max(0, min(100, (int) $level)) / 100, 1));
@endphp
<svg viewBox="0 0 22 12" aria-hidden="{{ $title ? 'false' : 'true' }}" @if ($title) role="img" aria-label="{{ $title }}" @endif {{ $attributes->class('h-3 w-[22px] shrink-0') }}>
    @if ($title)<title>{{ $title }}</title>@endif
    <rect x="0.75" y="0.75" width="18" height="10.5" rx="2.5" fill="none" stroke="currentColor" stroke-width="1.3" opacity=".55" />
    <rect x="19.6" y="3.8" width="1.8" height="4.4" rx=".8" fill="currentColor" opacity=".55" />
    <rect x="2.3" y="2.3" width="{{ $width }}" height="7.4" rx="1.3" fill="{{ $fill }}" />
</svg>
