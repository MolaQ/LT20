{{--
    Jeden pojedynek zespołu gracza (App\Support\LiveTeam) jako zwijany panel: wynik teraz i zakres, skąd są gole
    i pełna rozpiska obu stron (typ, każdy zawodnik, każde pytanie). Zespół gracza zawsze po lewej.
    Parametry: $panel, $live (czy kolejka trwa), $open (rozwinięty na start), $lech ([gole Lecha, gole rywala]).
--}}
@php
    $fx = $panel['fixture'];
    [$home, $away] = [$panel['home'], $panel['away']];
    $now = [$fx['home']['now'], $fx['away']['now']];
    $decided = $fx['decided'] ?? false;
    $hn = $home['numbers'];
    $an = $away['numbers'];
    $virtual = $away['virtual'] ?? false;

    // Werdykt dla zespołu gracza: teraz (na żywo) albo końcowy (z rzutami karnymi w pucharze rozstrzygniętymi doświadczeniem i czasem typu).
    $winner = $fx['winner'] ?? null;
    $verdict = match (true) {
        $winner === 'home' || ($winner === null && $now[0] > $now[1]) => ['win', $live ? __('winning') : __('won')],
        $winner === 'away' || ($winner === null && $now[0] < $now[1]) => ['loss', $live ? __('losing') : __('lost the game')],
        default => ['draw', $live ? __('drawing') : __('draw')],
    };
    $tone = ['win' => 'bg-good-soft text-good', 'loss' => 'bg-bad-soft text-bad', 'draw' => 'bg-ui-raised text-ui-ink'][$verdict[0]];

    // Komórka z liczbą: stan teraz i zakres albo „pewne” / „przepadło”.
    $cell = function (?array $r) use ($live) {
        $base = 'flex min-w-14 flex-col items-center rounded-xl px-1 py-1 font-display text-xl font-bold leading-tight tabular-nums';
        if ($r === null) {
            return [$base.' bg-ui-raised text-ui-muted', '—', ''];
        }
        $state = $r['state'] ?? null;

        return match (true) {
            $state === 'lost' => [$base.' bg-ui-raised text-ui-muted line-through', $r['now'], __('lost')],
            $state === 'none' && $r['min'] === $r['max'] => [$base.' bg-ui-raised text-ui-muted', $r['now'], ''],
            $r['min'] === $r['max'] => [$base.' bg-good-soft text-good', $r['now'], $live ? __('certain') : ''],
            default => [$base.' live-dash bg-lech-50 dark:bg-lech-950/40', $r['now'], $r['min'].'–'.$r['max']],
        };
    };
    $rows = [
        [__('Tip'), $hn['tip'] ?? null, $an['tip'] ?? null],
        [__('Goals and assists'), $hn['players'] ?? null, $an['players'] ?? null],
        [__('Attack questions'), $hn['qa'] ?? null, $an['qa'] ?? null],
        [__('Attack'), $hn['attack'] ?? null, $an['attack'] ?? null, true],
        [__('Clean sheets'), $hn['clean'] ?? null, $an['clean'] ?? null],
        [__('Defence questions'), $hn['qd'] ?? null, $an['qd'] ?? null],
        [__('Defence'), $hn['defense'] ?? null, $an['defense'] ?? null, true],
    ];

    $statusChip = [
        'played' => ['bg-good-soft text-good', __('played')],
        'bench' => ['bg-ui-raised text-ui-muted', __('bench')],
        'absent' => ['bg-ui-raised text-ui-muted', __('not in the squad')],
        'resting' => ['bg-ui-raised text-ui-muted line-through', __('resting')],
    ];
    $questionChip = [
        'hit' => ['bg-good-soft text-good', __('hit')],
        'open' => ['live-dash bg-lech-50 text-club dark:bg-lech-950/40', __('waiting')],
        'miss' => ['bg-bad-soft text-bad', __('a miss')],
        'void' => ['bg-ui-raised text-ui-muted line-through', __('voided')],
    ];
@endphp

<details @if ($open) open @endif class="group overflow-hidden rounded-2xl border border-ui-line bg-ui-surface">
    <summary class="flex cursor-pointer list-none items-center gap-3 px-4 py-3 [&::-webkit-details-marker]:hidden">
        @if ($live && !$decided)
            <span class="live-dot size-2.5 shrink-0 rounded-full bg-red-500"></span>
        @endif
        <span class="min-w-0 flex-1">
            <span class="block truncate text-xs font-semibold uppercase tracking-wide text-ui-muted">{{ $panel['competition'] }}</span>
            <span class="block truncate font-semibold">{{ $home['name'] }} – {{ $away['name'] }}</span>
        </span>
        <span class="shrink-0 rounded-lg px-2.5 py-1 text-center {{ $tone }}">
            <span class="block font-display text-2xl font-bold leading-none tabular-nums">{{ $now[0] }}:{{ $now[1] }}</span>
            <span class="block text-[10px] font-semibold uppercase tracking-wide">{{ $verdict[1] }}</span>
        </span>
        <x-ui.icon name="chevron-down" variant="micro" class="shrink-0 opacity-70 transition group-open:rotate-180" />
    </summary>

    <div class="space-y-4 border-t border-ui-line px-4 py-4">
        {{-- Tablica: teraz i zakres, najgorzej i najlepiej --}}
        <div class="lech-banner grid grid-cols-[1fr_auto_1fr] items-center gap-x-3 gap-y-1 rounded-xl px-4 py-4 text-center">
            <span class="truncate rounded-md bg-white/15 px-2 py-1 text-sm font-semibold">{{ $home['name'] }}</span>
            <span class="text-[10px] font-semibold uppercase tracking-widest opacity-70">{{ $live ? __('now') : __('final') }}</span>
            <span class="truncate rounded-md bg-white/15 px-2 py-1 text-sm font-semibold">{{ $away['name'] }}</span>
            <span class="font-display text-5xl font-bold tabular-nums">{{ $now[0] }}</span>
            <span class="font-display text-3xl font-bold opacity-60">:</span>
            <span class="font-display text-5xl font-bold tabular-nums">{{ $now[1] }}</span>
            @if ($live && !$decided)
                <span class="text-xs tabular-nums opacity-80">{{ __('from :min to :max', ['min' => $fx['home']['min'], 'max' => $fx['home']['max']]) }}</span>
                <span></span>
                <span class="text-xs tabular-nums opacity-80">{{ __('from :min to :max', ['min' => $fx['away']['min'], 'max' => $fx['away']['max']]) }}</span>
            @endif
        </div>
        @if ($live && !$decided)
            <div class="grid grid-cols-2 gap-2 text-center text-sm">
                <div class="rounded-xl bg-ui-raised px-2 py-1.5">{{ __('Worst case') }} <b class="font-display tabular-nums">{{ $fx['worst'][0] }}:{{ $fx['worst'][1] }}</b></div>
                <div class="rounded-xl bg-ui-raised px-2 py-1.5">{{ __('Best case') }} <b class="font-display tabular-nums">{{ $fx['best'][0] }}:{{ $fx['best'][1] }}</b></div>
            </div>
        @elseif ($live)
            <p class="rounded-xl bg-good-soft px-3 py-2 text-center text-sm font-semibold text-good">{{ __('This result can no longer change.') }}</p>
        @endif

        {{-- Szanse na zwycięstwo (App\Support\LiveOdds) i ich zmiana w trakcie meczu --}}
        @php
            $odds = $panel['odds'] ?? null;
            $history = $panel['history'] ?? [];
        @endphp
        @if ($odds && !$decided)
            <div class="space-y-2">
                <div class="flex items-end justify-between gap-2">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Chances of :team', ['team' => $home['name']]) }}</p>
                    <p class="font-display text-3xl font-bold leading-none tabular-nums text-good">{{ $odds['win'] }}%</p>
                </div>
                <div class="flex h-3 overflow-hidden rounded-full bg-ui-raised" role="img" aria-label="{{ __('win :win%, draw :draw%, loss :loss%', ['win' => $odds['win'], 'draw' => $odds['draw'], 'loss' => $odds['loss']]) }}">
                    <span class="bg-good" style="width: {{ $odds['win'] }}%"></span>
                    <span class="bg-ui-muted/40" style="width: {{ $odds['draw'] }}%"></span>
                    <span class="bg-bad" style="width: {{ $odds['loss'] }}%"></span>
                </div>
                <div class="flex justify-between text-xs font-semibold tabular-nums">
                    <span class="text-good">{{ __('win') }} {{ $odds['win'] }}%</span>
                    @if (!$panel['tiebreak'])
                        <span class="text-ui-muted">{{ __('draw') }} {{ $odds['draw'] }}%</span>
                    @endif
                    <span class="text-bad">{{ __('loss') }} {{ $odds['loss'] }}%</span>
                </div>
                <details class="text-xs text-ui-muted">
                    <summary class="cursor-pointer font-semibold">{{ __('How is this counted?') }}</summary>
                    <ul class="mt-1 list-disc space-y-0.5 ps-4">
                        <li>{{ __('About :minutes minutes left. On average Lech scores :for and concedes :against per match (played matchdays).', ['minutes' => $odds['rest_minutes'], 'for' => number_format($odds['rates'][0], 1, ',', ''), 'against' => number_format($odds['rates'][1], 1, ',', '')]) }}</li>
                        <li>{{ __('Each further Lech goal gives :team a point (goal or assist) with a :chance% chance: fielded players on the pitch, forwards most often, substitutes only if they still come on.', ['team' => $home['name'], 'chance' => (int) round($odds['per_goal'][0] * 100)]) }}</li>
                        @unless ($virtual)
                            <li>{{ __('For :team the chance is :chance%.', ['team' => $away['name'], 'chance' => (int) round($odds['per_goal'][1] * 100)]) }}</li>
                        @endunless
                        <li>{{ __('A goal of Lech\'s rival takes away the clean sheets.') }}</li>
                        <li>{{ trans_choice('{0} No question is waiting.|{1} :count question is waiting: 50/50.|[2,4] :count questions are waiting: 50/50 each.|[5,*] :count questions are waiting: 50/50 each.', $odds['open'], ['count' => $odds['open']]) }}</li>
                        @if ($panel['tiebreak'])
                            <li>{{ __('A draw goes to the side with more experience, then to the earlier tip.') }}</li>
                        @endif
                    </ul>
                </details>
            </div>
        @endif
        @if (count($history) > 1)
            @php
                $count = count($history);
                $pts = fn (string $key) => collect($history)->map(fn ($row, $i) => round($i / ($count - 1) * 300, 1).','.round(100 - $row[$key], 1))->implode(' ');
            @endphp
            <div class="space-y-1">
                <p class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Chances during the match') }}</p>
                <svg viewBox="-4 -4 308 108" class="h-28 w-full" preserveAspectRatio="none" role="img" aria-label="{{ __('Chances during the match') }}">
                    <line x1="0" y1="50" x2="300" y2="50" class="stroke-ui-line" stroke-dasharray="3 3" vector-effect="non-scaling-stroke" />
                    <polyline points="{{ $pts('loss') }}" fill="none" class="stroke-bad" stroke-width="2" vector-effect="non-scaling-stroke" />
                    <polyline points="{{ $pts('win') }}" fill="none" class="stroke-good" stroke-width="2.5" vector-effect="non-scaling-stroke" />
                    @foreach ($history as $i => $row)
                        <circle cx="{{ round($i / ($count - 1) * 300, 1) }}" cy="{{ 100 - $row['win'] }}" r="2.5" class="fill-good"><title>{{ $row['label'] }}: {{ $row['win'] }}%</title></circle>
                    @endforeach
                </svg>
                <div class="flex justify-between text-[11px] text-ui-muted">
                    <span>{{ $history[0]['label'] }}</span>
                    <span>{{ $history[$count - 1]['label'] }}</span>
                </div>
            </div>
        @endif

        {{-- Skąd gole: atak minus obrona rywala, na liczbach z tej chwili --}}
        <div class="space-y-1 rounded-xl bg-ui-raised/60 px-3 py-2 text-sm">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Where the goals come from') }}</p>
            @if ($virtual)
                <p>{{ __(':team: attack :attack = :goals goals', ['team' => $home['name'], 'attack' => $hn['attack']['now'] ?? 0, 'goals' => $now[0]]) }}</p>
                <p>{{ __('Lech Poznań: :lech goals of Lech (and own goals of your players :own) − your defence :defence = :goals goals', ['lech' => $lech[0], 'own' => $hn['own_goals'] ?? 0, 'defence' => $hn['defense']['now'] ?? 0, 'goals' => $now[1]]) }}</p>
            @else
                @foreach ([[$home, $hn, $an, $now[0]], [$away, $an, $hn, $now[1]]] as [$side, $mine, $theirs, $goals])
                    <p>
                        {{ __(':team: attack :attack − rival defence :defence = :goals goals', ['team' => $side['name'], 'attack' => $mine['attack']['now'] ?? 0, 'defence' => $theirs['defense']['now'] ?? 0, 'goals' => $goals]) }}
                        @if (($theirs['own_goals'] ?? 0) > 0)
                            <span class="text-ui-muted">{{ __('(with :own own goals of the rival\'s players)', ['own' => $theirs['own_goals']]) }}</span>
                        @endif
                    </p>
                @endforeach
            @endif
            @if ($panel['tiebreak'])
                <p class="text-ui-muted">{{ __('A draw is decided by the experience of the fielded players (:home – :away), then by who tipped first.', ['home' => number_format($home['experience'], 1, ',', ''), 'away' => number_format($away['experience'], 1, ',', '')]) }}</p>
            @endif
            @if ($fx['by_time'] ?? false)
                <p class="font-semibold">{{ __('Decided after a draw by experience or tip time.') }}</p>
            @endif
        </div>

        {{-- Porównanie składników: lewa i prawa strona w jednym wierszu --}}
        @unless ($virtual)
            <div>
                @foreach ($rows as $row)
                    @php
                        [$label, $left, $right] = $row;
                        $total = $row[3] ?? false;
                        [$lClass, $lNow, $lSub] = $cell($left);
                        [$rClass, $rNow, $rSub] = $cell($right);
                    @endphp
                    <div class="grid grid-cols-[4.5rem_1fr_4.5rem] items-center gap-2 border-t border-ui-line py-1.5 {{ $total ? 'bg-ui-raised/40' : '' }}">
                        <span class="{{ $lClass }}">{{ $lNow }}<span class="font-sans text-[11px] font-medium text-ui-muted">{{ $lSub }}</span></span>
                        <span class="text-center text-sm {{ $total ? 'font-bold uppercase tracking-wide' : 'font-medium' }}">{{ $label }}</span>
                        <span class="{{ $rClass }}">{{ $rNow }}<span class="font-sans text-[11px] font-medium text-ui-muted">{{ $rSub }}</span></span>
                    </div>
                @endforeach
            </div>
        @endunless

        {{-- Rozpiska każdej strony --}}
        <div class="grid gap-4 {{ $virtual ? '' : 'md:grid-cols-2' }}">
            @foreach ($virtual ? [$home] : [$home, $away] as $side)
                @php($n = $side['numbers'])
                <section class="space-y-3 rounded-xl border border-ui-line p-3">
                    <h3 class="truncate font-display text-lg font-semibold">{{ $side['name'] }}</h3>

                    {{-- Typ --}}
                    <div class="text-sm">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Tip') }}</p>
                        @if ($n && $n['tip_score'])
                            @php($hits = $side['tip_hits'])
                            <p>
                                <b class="font-display tabular-nums">{{ $n['tip_score'][0] }}:{{ $n['tip_score'][1] }}</b>
                                <span class="text-ui-muted">{{ $live ? __('at the current score :score', ['score' => $lech[0].':'.$lech[1]]) : __('final score :score', ['score' => $lech[0].':'.$lech[1]]) }}</span>
                            </p>
                            @if ($hits)
                                <div class="mt-1 flex flex-wrap gap-1 text-xs font-semibold">
                                    @foreach ([[__('outcome'), $hits['outcome']], [__('goal difference'), $hits['diff']], [__('exact score'), $hits['exact']]] as [$what, $ok])
                                        <span class="rounded-lg px-2 py-0.5 {{ $ok ? 'bg-good-soft text-good' : 'bg-ui-raised text-ui-muted line-through' }}">{{ $what }} {{ $ok ? '+1' : '' }}</span>
                                    @endforeach
                                    <span class="rounded-lg bg-club px-2 py-0.5 text-club-ink">= {{ $hits['points'] }}</span>
                                </div>
                            @endif
                        @else
                            <p class="text-ui-muted">{{ $side['bot'] ? __('Bot: random tip') : __('no tip') }}</p>
                        @endif
                    </div>

                    {{-- Skład --}}
                    <div class="text-sm">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Fielded players') }}</p>
                        @forelse ($side['players'] as $p)
                            <div class="flex items-center gap-2 border-t border-ui-line py-1 first:border-t-0">
                                <span class="w-7 shrink-0 text-[11px] font-semibold text-ui-muted">{{ $p['position'] ? \App\Enums\PlayerPosition::from($p['position'])->short() : '' }}</span>
                                <span class="min-w-0 flex-1 truncate {{ $p['status'] === 'resting' ? 'text-ui-muted line-through' : '' }}">{{ $p['name'] }}</span>
                                <span class="flex shrink-0 flex-wrap justify-end gap-1 text-[11px] font-semibold">
                                    @if ($p['goals'])
                                        <span class="rounded-md bg-good-soft px-1.5 text-good">⚽ {{ $p['goals'] > 1 ? '×'.$p['goals'] : '' }}</span>
                                    @endif
                                    @if ($p['assists'])
                                        <span class="rounded-md bg-good-soft px-1.5 text-good">{{ __('A') }}{{ $p['assists'] > 1 ? '×'.$p['assists'] : '' }}</span>
                                    @endif
                                    @if ($p['own_goals'])
                                        <span class="rounded-md bg-bad-soft px-1.5 text-bad">{{ __('OG') }}{{ $p['own_goals'] > 1 ? '×'.$p['own_goals'] : '' }}</span>
                                    @endif
                                    @if ($p['defense'] > 0)
                                        <span class="rounded-md bg-good-soft px-1.5 text-good">🧤 +{{ $p['defense'] }}</span>
                                    @elseif ($p['clean'] === true && $live)
                                        <span class="live-dash rounded-md bg-lech-50 px-1.5 text-club dark:bg-lech-950/40">🧤 {{ __('still clean') }}</span>
                                    @elseif ($p['clean'] === false)
                                        <span class="rounded-md bg-ui-raised px-1.5 text-ui-muted line-through">🧤</span>
                                    @endif
                                    <span class="rounded-md px-1.5 {{ $statusChip[$p['status']][0] }}">{{ $statusChip[$p['status']][1] }}</span>
                                    @if ($p['experience'] > 0)
                                        <span class="rounded-md bg-ui-raised px-1.5 text-ui-muted" title="{{ __('Experience') }}">{{ __('exp.') }} {{ number_format($p['experience'], 1, ',', '') }}</span>
                                    @endif
                                </span>
                            </div>
                        @empty
                            <p class="text-ui-muted">{{ __('No fielded players.') }}</p>
                        @endforelse
                    </div>

                    {{-- Pytania po stronach --}}
                    @foreach (['attack' => __('Attack questions'), 'defense' => __('Defence questions')] as $sideKey => $title)
                        @php($list = $side['questions'][$sideKey])
                        @php($missed = collect($list)->contains('status', 'miss'))
                        <div class="text-sm">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ $title }}</p>
                            @if ($missed)
                                <p class="mb-1 rounded-lg bg-bad-soft px-2 py-1 text-xs font-semibold text-bad">{{ __('A miss: the whole bonus of this side is zero.') }}</p>
                            @endif
                            @forelse ($list as $q)
                                <div class="flex items-start gap-2 border-t border-ui-line py-1 first:border-t-0">
                                    <span class="min-w-0 flex-1 leading-snug">{{ $q['text'] }}</span>
                                    <span class="shrink-0 text-[11px] font-bold">{{ $q['answer'] ? __('Yes') : __('No') }}</span>
                                    <span class="shrink-0 rounded-md px-1.5 text-[11px] font-semibold {{ $questionChip[$q['status']][0] }}">{{ $questionChip[$q['status']][1] }}</span>
                                </div>
                            @empty
                                <p class="text-ui-muted">{{ $side['bot'] ? __('Bots do not answer questions.') : __('no answers') }}</p>
                            @endforelse
                        </div>
                    @endforeach
                </section>
            @endforeach
        </div>
    </div>
</details>
