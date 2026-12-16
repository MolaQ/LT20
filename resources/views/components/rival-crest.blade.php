{{--
    Tarcza rywala Lecha (16.12.2026): prawdziwych herbów klubów nie trzymamy, więc rysujemy tarczę w barwach
    z panelu Rywale (Rival::colorsFor, pionowe pasy) ze skrótem nazwy. Bez zapisanych barw: granat i błękit.
    Użycie: <x-rival-crest :name="$matchday->opponent" :size="64" class="…" />
--}}
@props(['name', 'size' => 48])
@php
    $rcColors = \App\Models\Rival::colorsFor($name) ?: \App\Support\MatchdayGraphics::FALLBACK;
    $rcShorts = once(fn () => \App\Models\Rival::query()->get(['name', 'short_name'])->mapWithKeys(fn ($r) => [mb_strtolower($r->name) => $r->short_name])->all());
    $rcShort = mb_strtoupper(filled($rcShorts[mb_strtolower(trim((string) $name))] ?? null) ? $rcShorts[mb_strtolower(trim((string) $name))] : mb_substr(trim((string) $name), 0, 3));
    $rcInk = \App\Support\MatchdayGraphics::ink($rcColors[0]);
    $rcId = 'rc' . substr(md5((string) $name . $size), 0, 8);
    $rcCount = count($rcColors);
@endphp
<span {{ $attributes->class('inline-flex shrink-0') }} aria-hidden="true">
    <svg width="{{ $size }}" height="{{ round($size * 1.15) }}" viewBox="0 0 100 115" xmlns="http://www.w3.org/2000/svg">
        <defs>
            <clipPath id="{{ $rcId }}"><path d="M50 3 L94 16 V55 C94 84 74 102 50 112 C26 102 6 84 6 55 V16 Z" /></clipPath>
        </defs>
        <g clip-path="url(#{{ $rcId }})">
            @foreach ($rcColors as $i => $color)
                <rect x="{{ round($i * 100 / $rcCount, 2) }}" y="0" width="{{ round(100 / $rcCount, 2) + 0.5 }}" height="115" fill="{{ $color }}" />
            @endforeach
            <rect x="0" y="40" width="100" height="30" fill="{{ $rcColors[0] }}" />
        </g>
        <path d="M50 3 L94 16 V55 C94 84 74 102 50 112 C26 102 6 84 6 55 V16 Z" fill="none" stroke="rgb(0 0 0 / 0.25)" stroke-width="4" />
        <text x="50" y="62" text-anchor="middle" font-family="Anton, Impact, sans-serif" font-size="{{ mb_strlen($rcShort) > 3 ? 20 : 26 }}" fill="{{ $rcInk }}" letter-spacing="1">{{ $rcShort }}</text>
    </svg>
</span>
