{{--
    Typy kibiców na mecz (App\Support\RivalPages::crowd / crowdFor, 25.12.2026). Jeden wygląd na stronie głównej,
    na stronie typowania i na stronie rywala: pasek w kolejności meczu (gospodarz, remis, gość) z procentami w środku,
    pod nim podpisy w trzech równych kolumnach, liczba typów i najczęstszy wynik.

    Najczęstszy wynik przed pierwszym gwizdkiem widzi tylko gracz, który już zatypował (crowdFor dodaje go z mine),
    reszta dostaje podpowiedź, że zobaczy go po zapisaniu typu. Po meczu: liczba dokładnych trafień.
    Pasek odsłania się od lewej (ui-reveal), liczba typów odlicza w górę (uiCountUp).

    Parametry: crowd, name (rywal), colors (barwy rywala), clubShort, home (Lech gospodarzem, domyślnie true),
    compact (wiersz w historii meczów, bez nagłówka i kafelka), title (nagłówek, domyślnie „Jak typują kibice”).
--}}
@php
    $compact = $compact ?? false;
    $home = $home ?? true;
    $mine = $crowd['mine'] ?? null;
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
    if (! $home) {
        $parts = array_reverse($parts);
    }
    $count = (int) $crowd['count'];
@endphp

<div @class(['space-y-3' => ! $compact, 'space-y-1.5' => $compact])>
    @if (! $compact)
        <div class="flex items-baseline justify-between gap-3">
            <p class="font-display text-lg font-bold">{{ $title ?? __('How the fans tip') }}</p>
            <p class="shrink-0 text-xs text-ui-muted">
                {!! trans_choice(':count tip|:count tips', $count, ['count' => '<b class="tabular-nums text-ui-ink" x-data="uiCountUp(' . $count . ')">' . $count . '</b>']) !!}
            </p>
        </div>

        @if ($mine)
            <div class="ui-rise flex items-center gap-3 rounded-xl bg-club/10 p-3 ring-1 ring-club/20">
                <span class="shrink-0 rounded-lg bg-club px-2.5 py-1 font-display text-xl font-bold tabular-nums text-club-ink">{{ $mine['score'] }}</span>
                <p class="min-w-0 text-sm">
                    <b>{{ __('Your tip.') }}</b>
                    {{ __('The same score was tipped by :percent% of the fans.', ['percent' => $mine['percent']]) }}
                </p>
            </div>
        @endif
    @endif

    @if ($crowd['lech'] === null)
        <p class="text-sm text-ui-muted">
            {{ $count > 0 ? __('Too few tips to show the split yet.') : __('No tips yet. Be the first!') }}
        </p>
    @else
        <div @class([
                'flex overflow-hidden bg-ui-raised font-bold text-white',
                'h-9 rounded-xl text-sm' => ! $compact,
                'h-2.5 rounded-full' => $compact,
            ]) role="img" aria-label="{{ collect($parts)->map(fn ($p) => $p[0] . ' ' . $p[1] . '%')->implode(', ') }}">
            @foreach ($parts as [$label, $percent, $color])
                @if ($percent > 0)
                    <span class="ui-reveal flex min-w-0 items-center justify-center" style="--i: {{ $loop->index }}; width: {{ $percent }}%; background: {{ $color }}">
                        @if (! $compact && $percent >= 12)
                            <span class="tabular-nums drop-shadow-sm">{{ $percent }}%</span>
                        @endif
                    </span>
                @endif
            @endforeach
        </div>
        <ul class="grid grid-cols-3 gap-2 text-xs">
            @foreach ($parts as $i => [$label, $percent, $color])
                <li @class(['flex min-w-0 items-center gap-1.5', 'justify-center' => $i === 1, 'justify-end' => $i === 2])>
                    <span class="size-2 shrink-0 rounded-full" style="background: {{ $color }}"></span>
                    <span class="truncate text-ui-muted">{{ $label }}</span>
                    {{-- W pełnym pasku procent jest w środku segmentu, tu tylko przy wąskim segmencie --}}
                    @if ($compact || $percent < 12)
                        <b class="shrink-0 tabular-nums">{{ $percent }}%</b>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if ($compact)
        <p class="text-xs text-ui-muted">
            {{ trans_choice(':count tip|:count tips', $count, ['count' => $count]) }}
            @if ($crowd['popular'])
                · {{ __('most common score :score', ['score' => $crowd['popular']]) }}
            @endif
            @if ($crowd['exact'] !== null)
                · {{ trans_choice(':count exact score|:count exact scores', $crowd['exact'], ['count' => $crowd['exact']]) }}
            @endif
        </p>
    @elseif ($crowd['lech'] !== null)
        @if ($crowd['popular'])
            <div class="flex items-center gap-3 rounded-xl border border-ui-line bg-ui-raised/60 p-3">
                <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-gold/15 text-gold ring-1 ring-gold/25"><x-ui.icon name="star" variant="micro" class="size-5" /></span>
                <div class="min-w-0 flex-1">
                    <p class="text-[11px] font-bold uppercase tracking-wide text-ui-muted">{{ __('most common score') }}</p>
                    <p class="font-display text-xl font-bold tabular-nums">
                        {{ $crowd['popular'] }}
                        <span class="text-sm font-medium text-ui-muted">· {{ __(':percent% of tips', ['percent' => $count > 0 ? (int) round($crowd['popular_count'] * 100 / $count) : 0]) }}</span>
                    </p>
                </div>
                @if ($crowd['exact'] !== null)
                    <span class="shrink-0 text-right text-xs text-ui-muted">{{ trans_choice(':count exact score|:count exact scores', $crowd['exact'], ['count' => $crowd['exact']]) }}</span>
                @endif
            </div>
        @elseif (! $crowd['started'])
            <p class="flex items-center gap-2 rounded-xl border border-dashed border-ui-line p-3 text-xs text-ui-muted">
                <x-ui.icon name="lock-closed" variant="micro" class="size-4 shrink-0" />
                {{ __('You will see the most common score after saving your tip.') }}
            </p>
        @endif
    @endif
</div>
