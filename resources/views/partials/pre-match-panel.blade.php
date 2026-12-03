{{--
    Szanse na zwycięstwo przed pierwszym gwizdkiem (App\Support\PreMatch). Zespół gracza po lewej, liczony z tego, co już
    ustawił; rywal ze średnich, bo jego typ, skład i odpowiedzi są tajne do gwizdka. Gdy ogląda ktoś spoza pojedynku
    ($panel['own'] false), obie strony ze średnich. Parametry: $panel, $compact (bez nagłówka, np. w oknie pojedynku).
--}}
@php
    [$mine, $rival] = [$panel['mine'], $panel['rival']];
    $own = $panel['own'] ?? true;
    $compact ??= false;
    $odds = $panel['odds'];
    $num = fn (float $v) => rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
    $rows = [
        [__('Tip'), $mine['tip'], $rival['tip'],
            $mine['tip_sent'] ? __('Tip sent: up to 3 points to win.') : __('No tip yet: your average for the tip, :points.', ['points' => $num($mine['tip'])])],
        [__('Squad'), $mine['squad'], $rival['squad'],
            $mine['lineup'] > 0
                ? __(':count players picked: :unknown each (Lech\'s squad unknown) plus each one\'s average output in your club.', ['count' => $mine['lineup'], 'unknown' => $num(\App\Support\LiveOdds::UNKNOWN)])
                : __('No lineup yet: 6 × :unknown plus your average player output per game.', ['unknown' => $num(\App\Support\LiveOdds::UNKNOWN)])],
        [__('Questions'), $mine['questions'], $rival['questions'],
            $mine['average'] ? __('New team: :points for each question.', ['points' => $num(\App\Support\PreMatch::QUESTION)]) : __('Your average from the attack and defence questions, answered or not.')],
    ];
    if ($panel['tiebreak']) {
        $rows[] = [__('Experience'), $mine['bonus'], $rival['bonus'],
            __('Knockout: +1 for more experience in the club (:mine – :rival).', ['mine' => $num($mine['experience']), 'rival' => $num($rival['experience'])])];
    }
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

    <div class="space-y-1.5 rounded-xl bg-ui-raised/60 px-3 py-2 text-sm">
        <div class="grid grid-cols-[1fr_auto_auto] gap-x-3 text-[11px] font-semibold uppercase tracking-wide text-ui-muted">
            <span>{{ __('Chance points') }}</span>
            <span class="w-12 truncate text-right">{{ $own ? __('You') : $mine['name'] }}</span>
            <span class="w-12 truncate text-right">{{ $own ? __('Rival') : $rival['name'] }}</span>
        </div>
        @foreach ($rows as [$label, $a, $b, $why])
            <div class="grid grid-cols-[1fr_auto_auto] gap-x-3">
                <span class="font-semibold">{{ $label }}</span>
                <span class="w-12 text-right tabular-nums">{{ $num($a) }}</span>
                <span class="w-12 text-right tabular-nums text-ui-muted">{{ $num($b) }}</span>
                @if ($own)
                    <span class="col-span-3 text-xs text-ui-muted">{{ $why }}</span>
                @endif
            </div>
        @endforeach
        <div class="grid grid-cols-[1fr_auto_auto] gap-x-3 border-t border-ui-line pt-1.5 font-semibold">
            <span>{{ __('Total') }}</span>
            <span class="w-12 text-right tabular-nums">{{ $num($mine['total']) }}</span>
            <span class="w-12 text-right tabular-nums text-ui-muted">{{ $num($rival['total']) }}</span>
        </div>
    </div>

    <p class="text-xs text-ui-muted">
        {{ !$own
            ? __('Both teams count from their averages: tips, lineups and answers stay secret until kick-off.')
            : ($rival['average']
            ? __('The rival counts from the averages of all teams (no game in this competition yet): their tip, lineup and answers stay secret until kick-off.')
            : __('The rival counts from their averages: their tip, lineup and answers stay secret until kick-off.')) }}
    </p>
</div>
