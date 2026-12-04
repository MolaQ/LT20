{{--
    Pojedynek na żywo (App\Support\LiveScore) w oknie na stronie wyników: obie drużyny w jednym, równym układzie,
    ta sama pozycja w tym samym wierszu. Przy każdej liczbie stan teraz (duża cyfra) i zakres, co jeszcze może się stać.
    Kolory: zielone = pewne, przerywana ramka = może się zmienić, szare przekreślone = przepadło.
    Parametry: $duel (liveDuel strony wyników), $live (LiveScore::snapshot).
--}}
@php
    $fx = $duel['fixture'];
    [$home, $away] = [$duel['home'], $duel['away']];
    [$lechGoals, $opponentGoals] = $live['score'];
    $lechHome = (bool) ($live['is_home'] ?? true);
    $phase = \App\Support\LiveScore::phaseLabel($live['phase']);

    // Komórka z wartością: klasa i podpis (zakres, „pewne”, „przepadło”).
    $cell = function (?array $r, ?string $state = null) {
        $base = 'flex flex-col items-center rounded-xl py-1 font-display text-xl font-bold leading-tight tabular-nums';
        if ($r === null) {
            return [$base.' bg-ui-raised text-ui-muted', '—', '–'];
        }
        $state ??= $r['state'] ?? null;

        return match (true) {
            $state === 'lost' => [$base.' bg-ui-raised text-ui-muted line-through', $r['now'], __('lost')],
            $state === 'none' => [$base.' bg-ui-raised text-ui-muted', $r['now'], '—'],
            $r['min'] === $r['max'] => [$base.' bg-good-soft text-good', $r['now'], __('certain')],
            default => [$base.' live-dash bg-lech-50 dark:bg-lech-950/40', $r['now'], $r['min'].'–'.$r['max']],
        };
    };
    $tipText = fn (?array $side) => $side && $side['tip_score'] ? \App\Support\ScoreLine::format($lechHome, $side['tip_score'][0], $side['tip_score'][1]) : __('no tip');
    $qText = fn (?array $q) => $q === null || $q['state'] === 'none' ? __('no answers') : ($q['state'] === 'lost' ? __('a miss') : __(':hits hit, :open open', ['hits' => $q['hits'], 'open' => $q['open']]));
    $rows = [
        __('Attack') => [
            [__('Tip'), $tipText($home).' · '.$tipText($away), $home['tip'] ?? null, $away['tip'] ?? null],
            [__('Goals and assists'), null, $home['players'] ?? null, $away['players'] ?? null],
            [__('Attack questions'), null, $home['qa'] ?? null, $away['qa'] ?? null],
            [__('Total attack'), null, $home['attack'] ?? null, $away['attack'] ?? null, true],
        ],
        __('Defence') => [
            [__('Clean sheets'), null, $home['clean'] ?? null, $away['clean'] ?? null],
            [__('Defence questions'), null, $home['qd'] ?? null, $away['qd'] ?? null],
            [__('Total defence'), null, $home['defense'] ?? null, $away['defense'] ?? null, true],
        ],
    ];
    $scale = max(1, $fx['home']['max'], $fx['away']['max']);
    $verdict = fn (array $pair) => $pair[0] > $pair[1] ? __('a win') : ($pair[0] < $pair[1] ? __('a loss') : __('a draw'));
    $now = [$fx['home']['now'], $fx['away']['now']];
@endphp
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
            <x-ui.heading size="lg">{{ $duel['competition'] }}</x-ui.heading>
            <x-ui.text size="sm">{{ __('Live duel') }}</x-ui.text>
        </div>
        <x-ui.badge color="red">{{ __('LIVE') }} · {{ $phase }}</x-ui.badge>
    </div>

    {{-- Tablica: obie drużyny tak samo, teraz i zakres bramek --}}
    <div class="lech-banner grid grid-cols-[1fr_auto_1fr] items-center gap-x-3 gap-y-1 rounded-xl px-4 py-4 text-center">
        <span class="truncate rounded-md bg-white/15 px-2 py-1 text-sm font-semibold">{{ $duel['home_name'] }}</span>
        <span class="text-[10px] font-semibold uppercase tracking-widest opacity-70">{{ __('now') }}</span>
        <span class="truncate rounded-md bg-white/15 px-2 py-1 text-sm font-semibold">{{ $duel['away_name'] }}</span>
        <span class="font-display text-5xl font-bold tabular-nums">{{ $now[0] }}</span>
        <span class="font-display text-3xl font-bold opacity-60">:</span>
        <span class="font-display text-5xl font-bold tabular-nums">{{ $now[1] }}</span>
        <span class="text-xs tabular-nums opacity-80">{{ __('from :min to :max', ['min' => $fx['home']['min'], 'max' => $fx['home']['max']]) }}</span>
        <span></span>
        <span class="text-xs tabular-nums opacity-80">{{ __('from :min to :max', ['min' => $fx['away']['min'], 'max' => $fx['away']['max']]) }}</span>
    </div>

    <div class="flex items-center justify-between gap-2 rounded-xl border border-lech-200 bg-lech-50/60 px-3 py-2 text-sm dark:border-lech-800 dark:bg-lech-950/40">
        @if ($lechHome)
            <span><span class="font-bold text-club">Lech</span> {{ $lechGoals }}:{{ $opponentGoals }} {{ $live['opponent'] ?? '' }}</span>
        @else
            <span>{{ $live['opponent'] ?? '' }} {{ $opponentGoals }}:{{ $lechGoals }} <span class="font-bold text-club">Lech</span></span>
        @endif
        <x-ui.badge size="sm" color="zinc">{{ $phase }}</x-ui.badge>
    </div>

    {{-- Najgorzej, teraz, najlepiej (dla drużyny po lewej) --}}
    <div class="grid grid-cols-3 gap-2 text-center">
        <div class="rounded-xl bg-ui-raised px-1 py-2">
            <div class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Worst') }}</div>
            <div class="font-display text-xl font-bold tabular-nums">{{ $fx['worst'][0] }}:{{ $fx['worst'][1] }}</div>
        </div>
        <div class="rounded-xl bg-club px-1 py-2 text-club-ink">
            <div class="text-[11px] font-semibold uppercase tracking-wide opacity-80">{{ __('Now') }}</div>
            <div class="font-display text-xl font-bold tabular-nums">{{ $now[0] }}:{{ $now[1] }}</div>
            <div class="text-[11px] font-semibold">{{ $verdict($now) }}</div>
        </div>
        <div class="rounded-xl bg-ui-raised px-1 py-2">
            <div class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Best') }}</div>
            <div class="font-display text-xl font-bold tabular-nums">{{ $fx['best'][0] }}:{{ $fx['best'][1] }}</div>
        </div>
    </div>

    {{-- Wiersze: wartość po lewej, nazwa w środku, wartość po prawej --}}
    <div>
        @foreach ($rows as $group => $groupRows)
            <div class="pb-1 pt-3 text-center text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ $group }}</div>
            @foreach ($groupRows as $row)
                @php
                    [$label, $note, $left, $right] = $row;
                    $total = $row[4] ?? false;
                    if ($label === __('Attack questions') || $label === __('Defence questions')) {
                        $note = $qText($left).' · '.$qText($right);
                    }
                    if ($label === __('Clean sheets') && $left && $left['state'] === 'lost') {
                        $note = __('Lech conceded');
                    }
                    [$lClass, $lNow, $lSub] = $cell($left);
                    [$rClass, $rNow, $rSub] = $cell($right);
                @endphp
                <div class="grid grid-cols-[4.5rem_1fr_4.5rem] items-center gap-2 border-t border-ui-line py-1.5">
                    <span class="{{ $lClass }} {{ $total ? '!bg-ui-raised' : '' }}">{{ $lNow }}<span class="font-sans text-[11px] font-medium text-ui-muted {{ str_contains($lClass, 'line-through') ? 'no-underline' : '' }}">{{ $lSub }}</span></span>
                    <span class="text-center text-sm {{ $total ? 'font-bold' : 'font-medium' }} leading-tight">
                        {{ $label }}
                        @if ($note)
                            <span class="block text-[11px] font-normal text-ui-muted">{{ $note }}</span>
                        @endif
                    </span>
                    <span class="{{ $rClass }} {{ $total ? '!bg-ui-raised' : '' }}">{{ $rNow }}<span class="font-sans text-[11px] font-medium text-ui-muted">{{ $rSub }}</span></span>
                </div>
            @endforeach
        @endforeach
        <div class="pb-1 pt-3 text-center text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Goals = attack − rival defence') }}</div>
        <div class="grid grid-cols-[4.5rem_1fr_4.5rem] items-center gap-2 border-t border-ui-line py-1.5">
            <span class="flex flex-col items-center rounded-xl bg-club py-1 font-display text-2xl font-bold leading-tight tabular-nums text-club-ink">{{ $fx['home']['now'] }}<span class="font-sans text-[11px] font-medium opacity-80">{{ $fx['home']['min'] }}–{{ $fx['home']['max'] }}</span></span>
            <span class="text-center text-sm font-bold">{{ __('Goals') }}</span>
            <span class="flex flex-col items-center rounded-xl bg-club py-1 font-display text-2xl font-bold leading-tight tabular-nums text-club-ink">{{ $fx['away']['now'] }}<span class="font-sans text-[11px] font-medium opacity-80">{{ $fx['away']['min'] }}–{{ $fx['away']['max'] }}</span></span>
        </div>
    </div>

    {{-- Skale bramek: zakres i kropka „teraz” --}}
    <div class="space-y-2">
        @foreach ([[$duel['home_name'], $fx['home']], [$duel['away_name'], $fx['away']]] as [$name, $goals])
            <div>
                <div class="mb-1 truncate text-xs font-semibold text-ui-muted">{{ __(':team: goals from :min to :max, now :now', ['team' => $name, 'min' => $goals['min'], 'max' => $goals['max'], 'now' => $goals['now']]) }}</div>
                <div class="relative h-3.5 rounded-full bg-ui-raised">
                    <span class="absolute inset-y-0 rounded-full bg-club/25" style="left: {{ $goals['min'] / $scale * 100 }}%; width: {{ max(2, ($goals['max'] - $goals['min']) / $scale * 100) }}%"></span>
                    <span class="absolute -top-[3px] size-5 -translate-x-1/2 rounded-full border-[3px] border-ui-surface bg-club" style="left: {{ $goals['now'] / $scale * 100 }}%"></span>
                </div>
            </div>
        @endforeach
    </div>

    {{-- Kto punktował ze składu --}}
    @foreach ([[$duel['home_name'], $home], [$duel['away_name'], $away]] as [$name, $side])
        @if ($side && $side['players']['list'] !== [])
            <div class="text-sm">
                <span class="font-semibold">{{ $name }}:</span>
                @foreach ($side['players']['list'] as $player)
                    <span class="text-ui-muted">{{ $player['name'] }}@if ($player['goals']) ⚽{{ $player['goals'] > 1 ? '×'.$player['goals'] : '' }}@endif@if ($player['assists']) 🅰{{ $player['assists'] > 1 ? '×'.$player['assists'] : '' }}@endif@if ($player['clean']) 🧤@endif{{ $loop->last ? '' : ',' }}</span>
                @endforeach
            </div>
        @endif
    @endforeach

    <div class="flex flex-wrap gap-1.5 text-xs font-semibold">
        <span class="rounded-lg bg-good-soft px-2 py-0.5 text-good">{{ __('certain') }}</span>
        <span class="live-dash rounded-lg bg-lech-50 px-2 py-0.5 text-club dark:bg-lech-950/40">{{ __('range: what can still happen') }}</span>
        <span class="rounded-lg bg-ui-raised px-2 py-0.5 text-ui-muted line-through">{{ __('lost') }}</span>
    </div>
    <x-ui.text size="sm">{{ __('The big number is the state now, the small one is the range. Goals and assists of fielded players are certain once entered; every further goal raises the range. A miss in a question wipes the bonus of its side.') }}</x-ui.text>
</div>
