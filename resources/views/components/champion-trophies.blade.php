@props(['team' => null, 'keys' => null, 'size' => 16, 'framed' => false])
{{--
    Miniatury trofeów aktualnych mistrzów i triumfatorów rozgrywek (App\Support\Champions, wersja C):
    mały puchar w barwach rozgrywek (CompetitionColors: gradient bg1 -> bg2, obrys w kolorze akcentu z ciemną
    obwódką bg1, żeby był widoczny na jasnym i ciemnym tle). Pełny tytuł w podpowiedzi.
    Parametry: team (SeasonTeam) albo keys (lista kluczy trofeów), size (px), framed (kafelek pod trofeum, np. na ciemnym banerze).
    Bot-legenda (z trofeum Hall of Fame, Bot::legendIds) dostaje przed trofeami subtelną gwiazdkę.
    Na telefonie (poniżej sm) w wierszach tabel (bez framed) najwyżej 2 trofea i znak „+N”, żeby nie ucinać nazwy
    drużyny (09.12.2026, decyzja z podglądu pucharów obok nazwy); na komputerze i w kafelkach (framed) wszystkie.
--}}
@php
    $trophyKeys = $keys ?? \App\Support\Champions::of($team);
    $trophyNames = $trophyKeys === [] ? [] : \App\Support\HallOfFame::trophies();
    $isLegend = $team?->bot_id && isset(\App\Models\Bot::legendIds()[(int) $team->bot_id]);
    $mobileLimit = $framed ? null : 2;
    $hiddenOnMobile = $mobileLimit === null ? 0 : max(0, count($trophyKeys) - $mobileLimit);
    // Niebieski proporzec (27.12.2026): bez herbów (moduł wyłączony) mała fana przy nazwie posiadacza zamiast fany na herbie.
    $pennantMark = $team !== null && ! \App\Support\Crests::enabled() && \App\Support\Pennant::holds($team);
@endphp
@if ($trophyKeys !== [] || $isLegend || $pennantMark)
    <span {{ $attributes->class('inline-flex shrink-0 items-center gap-0.5 align-middle') }}>
        @if ($isLegend)
            <x-legend-mark />
        @endif
        @if ($pennantMark)
            <span title="{{ __('Blue pennant holder') }}" class="pennant-mini inline-flex" style="width: {{ (int) round($size * 1.25) }}px">{!! \App\Support\Pennant::flag(false) !!}</span>
        @endif
        @foreach (array_values($trophyKeys) as $trophyIndex => $trophyKey)
            @php
                $c = \App\Support\CompetitionColors::for($trophyKey);
                $gradientId = 'trophy-' . $trophyKey . '-' . \Illuminate\Support\Str::random(6);
                $title = __('Current holder: :title', ['title' => $trophyNames[$trophyKey] ?? $trophyKey]);
            @endphp
            <span title="{{ $title }}" class="{{ $framed ? 'rounded-md bg-white/15 p-1 ring-1 ring-white/20' : '' }} {{ $mobileLimit !== null && $trophyIndex >= $mobileLimit ? 'hidden sm:inline-flex' : 'inline-flex' }}">
                <svg width="{{ $size }}" height="{{ $size }}" viewBox="0 0 24 24" role="img" aria-label="{{ $title }}">
                    <defs>
                        <linearGradient id="{{ $gradientId }}" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0" stop-color="{{ $c['bg1'] }}" />
                            <stop offset="1" stop-color="{{ $c['bg2'] }}" />
                        </linearGradient>
                    </defs>
                    {{-- Ciemna obwódka pod spodem, na niej obrys w kolorze akcentu --}}
                    <g fill="none" stroke="{{ $c['bg1'] }}" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M7 3h10v5a5 5 0 0 1-10 0z" />
                        <path d="M7 5H4v1.5a3 3 0 0 0 3 3M17 5h3v1.5a3 3 0 0 1-3 3" />
                        <path d="M12 13v4M8 20.5h8" />
                    </g>
                    <g stroke="{{ $c['accent'] }}" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M7 3h10v5a5 5 0 0 1-10 0z" fill="url(#{{ $gradientId }})" />
                        <path d="M7 5H4v1.5a3 3 0 0 0 3 3M17 5h3v1.5a3 3 0 0 1-3 3" fill="none" />
                        <path d="M12 13v4M8 20.5h8" fill="none" />
                    </g>
                </svg>
            </span>
        @endforeach
        @if ($hiddenOnMobile > 0)
            <span class="text-[11px] leading-none font-bold tabular-nums opacity-70 sm:hidden" title="{{ implode(', ', array_map(fn ($k) => $trophyNames[$k] ?? $k, array_slice(array_values($trophyKeys), $mobileLimit))) }}">+{{ $hiddenOnMobile }}</span>
        @endif
    </span>
@endif
