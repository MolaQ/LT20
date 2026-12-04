{{--
    Szanse na zwycięstwo przed pierwszym gwizdkiem (App\Support\PreMatch): sam pasek szans, bez rozpiski, jak są liczone
    (sposób liczenia jest w zasadach). Parametry: $panel, $compact (bez nagłówka, np. w oknie pojedynku).
--}}
@php
    [$mine, $rival] = [$panel['mine'], $panel['rival']];
    $compact ??= false;
    $odds = $panel['odds'];
@endphp
<div class="space-y-3 rounded-2xl border border-ui-line bg-ui-surface px-4 py-3">
    @if (!$compact)
        <div>
            <span class="block truncate text-xs font-semibold uppercase tracking-wide text-ui-muted">{{ $panel['competition'] }}</span>
            <span class="block truncate font-semibold">{{ $mine['name'] }} – {{ $rival['name'] }}</span>
        </div>
    @endif

    <div class="space-y-2">
        <div class="flex items-end justify-between gap-2">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Chances of :team to win', ['team' => $mine['name']]) }}</p>
            <p class="font-display text-3xl font-bold leading-none tabular-nums text-good">{{ $odds['win'] }}%</p>
        </div>
        <div class="flex h-3 overflow-hidden rounded-full bg-ui-raised" role="img" aria-label="{{ __('win :win%, loss :loss%', ['win' => $odds['win'], 'loss' => $odds['loss']]) }}">
            <span class="bg-good" style="width: {{ $odds['win'] }}%"></span>
            <span class="bg-bad" style="width: {{ $odds['loss'] }}%"></span>
        </div>
        <div class="flex justify-between text-xs font-semibold tabular-nums">
            <span class="text-good">{{ $mine['name'] }} {{ $odds['win'] }}%</span>
            <span class="text-bad">{{ $rival['name'] }} {{ $odds['loss'] }}%</span>
        </div>
    </div>
</div>
