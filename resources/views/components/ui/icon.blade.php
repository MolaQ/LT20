{{--
    Ikony 2.0 bez Flux. Własne ikony skorupy (start, results, tip, club, more, chevron) albo Heroicons
    (resources/icons/heroicons.php) pod tymi samymi nazwami co we Flux. variant: outline (domyślnie), solid, mini, micro.
--}}
@props(['name', 'variant' => 'outline'])

@php
    $custom = in_array($name, ['start', 'results', 'tip', 'club', 'more', 'chevron', 'swords', 'shield', 'battle'], true);
    $solid = in_array($variant, ['solid', 'mini', 'micro'], true);
    $hero = $custom ? null : (once(fn () => require resource_path('icons/heroicons.php'))[$solid ? 'solid' : 'outline'][$name] ?? null);
    $sized = str_contains((string) $attributes->get('class'), 'size-');
    $default = $sized ? '' : match ($variant) { 'micro' => 'size-4', 'mini' => 'size-5', default => 'size-6' };
@endphp

@if ($name === 'nosacz')
{{-- Nosacz z memów (odznaka „Nosacz”): kolorowy obrazek, nie zależy od currentColor --}}
<svg viewBox="0 0 24 24" aria-hidden="true" {{ $attributes->class(['shrink-0', $default]) }}>
    <path d="M2.4 12.4c0 5.6 4.3 9.8 9.6 9.8s9.6-4.2 9.6-9.8c-1.3-1.6-2.8-2.3-4-2.3H6.4c-1.2 0-2.7.7-4 2.3z" fill="#f1e4cc"/>
    <path d="M4.8 11.8C4 5.6 7.6 1.8 12 1.8s8 3.8 7.2 10c-1.2-1.9-2.8-3-4.4-3.3L12 9.6 9.2 8.5c-1.6.3-3.2 1.4-4.4 3.3z" fill="#c4622d"/>
    <path d="M9 3.2c.8-.6 1.8-.9 3-.9M12.6 3.6c1.4 0 2.6.6 3.4 1.5" stroke="#9c4a1f" stroke-width=".5" stroke-linecap="round" fill="none"/>
    <path d="M7 11.4c0-1.6 1-2.6 2.4-2.9L12 9.6l2.6-1.1c1.4.3 2.4 1.3 2.4 2.9v2.8c0 3.3-2.2 5.9-5 5.9s-5-2.6-5-5.9z" fill="#eab48c"/>
    <circle cx="9.7" cy="11.5" r="1" fill="#2b1a10"/><circle cx="14.3" cy="11.5" r="1" fill="#2b1a10"/>
    <path d="M8.5 11.6a1.2 1.25 0 0 1 2.4 0zM13.1 11.6a1.2 1.25 0 0 1 2.4 0z" fill="#cf8f66"/>
    <path d="M8.4 11.6h2.6M13 11.6h2.6" stroke="#7a4128" stroke-width=".5" stroke-linecap="round"/>
    <path d="M11.3 12.2c-.4 2.2-3.2 3.6-3.2 6.7 0 2.1 1.7 3.4 3.9 3.4s3.9-1.3 3.9-3.4c0-3.1-2.8-4.5-3.2-6.7z" fill="#ea8a6c" stroke="#a84f37" stroke-width=".45"/>
    <path d="M10.9 21.3c.4.2.7.3 1.1.3s.7-.1 1.1-.3" stroke="#a84f37" stroke-width=".45" stroke-linecap="round" fill="none"/>
    <ellipse cx="10.5" cy="17.4" rx=".6" ry="1.3" fill="#fff" fill-opacity=".4"/>
</svg>
@elseif ($custom)
<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" {{ $attributes->class(['shrink-0', $default]) }}>
    @switch($name)
        @case('swords')
            {{-- Skrzyżowane miecze: pytanie ataku --}}
            <path d="M14.5 17.5 3 6V3h3l11.5 11.5" /><path d="m13 19 6-6" /><path d="m16 16 4 4" /><path d="m19 21 2-2" />
            <path d="M14.5 6.5 18 3h3v3l-3.5 3.5" /><path d="m5 14 4 4" /><path d="m7 17-3 3" /><path d="m3 19 2 2" />
            @break
        @case('shield')
            {{-- Tarcza: pytanie obrony --}}
            <path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z" /><path d="M12 7v10" />
            @break
        @case('battle')
            {{-- Skrzyżowane miecze na tarczy: pytanie z odpowiedzią, bez zdradzania strony bonusu --}}
            <path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z" /><path d="m9 9 6 6" /><path d="m15 9-6 6" /><path d="m8.5 13.5 2 2" /><path d="m15.5 13.5-2 2" />
            @break
        @case('start')
            <path d="M3 11 12 4l9 7" /><path d="M5 10v10h14V10" />
            @break
        @case('results')
            <path d="M6 20V10M12 20V4M18 20v-7" />
            @break
        @case('tip')
            <circle cx="12" cy="12" r="9" /><path d="m12 7 4 3-1.5 4.5h-5L8 10z" fill="currentColor" />
            @break
        @case('club')
            <path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z" />
            @break
        @case('more')
            <circle cx="5" cy="12" r="1.5" fill="currentColor" /><circle cx="12" cy="12" r="1.5" fill="currentColor" /><circle cx="19" cy="12" r="1.5" fill="currentColor" />
            @break
        @case('chevron')
            <path d="m9 6 6 6-6 6" />
            @break
    @endswitch
</svg>
@elseif ($solid)
<svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" data-slot="icon" {{ $attributes->class(['shrink-0', $default]) }}>{!! $hero !!}</svg>
@else
<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" data-slot="icon" {{ $attributes->class(['shrink-0', $default]) }}>{!! $hero !!}</svg>
@endif
