{{--
    Typy kibiców na mecz z rywalem (App\Support\RivalPages::crowd, 25.12.2026): pasek z udziałem typów na wygraną klubu,
    remis i wygraną rywala, liczba typów, po pierwszym gwizdku najczęstszy wynik, po meczu dokładne trafienia.
    compact = wiersz w historii meczów (bez nagłówka). Parametry: crowd, name (rywal), colors (barwy rywala), clubShort.
--}}
@php
    $compact = $compact ?? false;
    $rivalColor = $colors[0] ?? '#64748b';
    // Biały rywal na jasnym tle znika: wtedy druga barwa albo szary.
    if (in_array(strtolower($rivalColor), ['#ffffff', '#fff', '#fefefe'], true)) {
        $rivalColor = $colors[1] ?? '#64748b';
    }
    $parts = [
        [$clubShort, $crowd['lech'], 'var(--club-primary, #0b4ea2)'],
        [__('Drawn result'), $crowd['draw'], '#94a3b8'],
        [$name, $crowd['opponent'], $rivalColor],
    ];
@endphp

<div @class(['mt-4' => ! $compact])>
    @if (! $compact)
        <p class="text-sm font-semibold">{{ __('How the fans tip') }}</p>
    @endif
    @if ($crowd['lech'] === null)
        <p @class(['text-sm text-ui-muted', 'mt-1' => ! $compact])>
            {{ $crowd['count'] > 0 ? __('Too few tips to show the split yet.') : __('No tips yet. Be the first!') }}
        </p>
    @else
        <div @class(['flex h-2.5 overflow-hidden rounded-full bg-ui-raised', 'mt-2' => ! $compact]) role="img"
            aria-label="{{ collect($parts)->map(fn ($p) => $p[0] . ' ' . $p[1] . '%')->implode(', ') }}">
            @foreach ($parts as [$label, $percent, $color])
                @if ($percent > 0)
                    <span class="h-full" style="width: {{ $percent }}%; background: {{ $color }}"></span>
                @endif
            @endforeach
        </div>
        <ul @class(['mt-1.5 grid grid-cols-3 gap-2 text-xs', 'sm:text-sm' => ! $compact])>
            @foreach ($parts as $i => [$label, $percent, $color])
                <li @class(['flex min-w-0 items-center gap-1.5', 'justify-center' => $i === 1, 'justify-end' => $i === 2])>
                    <span class="size-2 shrink-0 rounded-full" style="background: {{ $color }}"></span>
                    <span class="truncate">{{ $label }}</span>
                    <b class="shrink-0 tabular-nums">{{ $percent }}%</b>
                </li>
            @endforeach
        </ul>
    @endif
    <p class="mt-1 text-xs text-ui-muted">
        {{ trans_choice(':count tip|:count tips', $crowd['count'], ['count' => $crowd['count']]) }}
        @if ($crowd['popular'])
            · {{ __('most common score :score', ['score' => $crowd['popular']]) }}
        @elseif (! $crowd['started'] && $crowd['lech'] !== null && ! $compact)
            · {{ __('the most common score is visible to premium until kick-off') }}
        @endif
        @if ($crowd['exact'] !== null)
            · {{ trans_choice(':count exact score|:count exact scores', $crowd['exact'], ['count' => $crowd['exact']]) }}
        @endif
    </p>
</div>
