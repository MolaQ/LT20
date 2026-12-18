{{--
    Jeden pojedynek zespołu gracza (App\Support\LiveTeam) jako zwijany panel: wynik teraz i zakres, skąd są gole
    i pełna rozpiska obu stron (typ, każdy zawodnik, każde pytanie). Zespół gracza zawsze po lewej.
    Parametry: $panel, $live (czy kolejka trwa), $ended (mecz Lecha po końcowym gwizdku), $open (rozwinięty na start),
    $lech ([gole Lecha, gole rywala]), $lechHome (Lech gospodarzem: wyniki pokazujemy jako gospodarz:gość). Przy każdym elemencie stan: pewne, na pewno nic, szansa (i ile może dać).
--}}
@php
    $fx = $panel['fixture'];
    [$home, $away] = [$panel['home'], $panel['away']];
    $lechHome ??= true;
    $lechLine = fn (int|string $l, int|string $o) => \App\Support\ScoreLine::format($lechHome, $l, $o);
    $now = [$fx['home']['now'], $fx['away']['now']];
    $decided = $fx['decided'] ?? false;
    $hn = $home['numbers'];
    $an = $away['numbers'];
    $virtual = $away['virtual'] ?? false;
    $ended ??= !$live;
    // Zawodnicy wystawieni przez obie strony (nie liczą się do szans żadnej z nich).
    $shared = array_intersect(array_column($home['players'], 'id'), array_column($away['players'], 'id'));

    // Werdykt dla zespołu gracza: teraz (na żywo) albo końcowy (z rzutami karnymi w pucharze rozstrzygniętymi doświadczeniem i czasem typu).
    $winner = $fx['winner'] ?? null;
    $verdict = match (true) {
        $winner === 'home' || ($winner === null && $now[0] > $now[1]) => ['win', $live ? __('winning') : __('won')],
        $winner === 'away' || ($winner === null && $now[0] < $now[1]) => ['loss', $live ? __('losing') : __('lost the game')],
        default => ['draw', $live ? __('drawing') : __('draw')],
    };
    $tone = ['win' => 'bg-good-soft text-good', 'loss' => 'bg-bad-soft text-bad', 'draw' => 'bg-ui-raised text-ui-ink'][$verdict[0]];

    // Kafelek z liczbą: pewne (pełny kolor), jeszcze otwarte (pulsująca przerywana ramka i „do N”), nic (przygaszone).
    $cell = function (?array $r) use ($live) {
        $base = 'flex min-w-16 flex-col items-center justify-center rounded-xl px-1 py-1 font-display text-2xl font-bold leading-tight tabular-nums';
        if ($r === null) {
            return [$base.' bg-ui-raised text-ui-muted', '—', ''];
        }
        $state = $r['state'] ?? null;
        $open = $live && ($r['min'] !== $r['max'] || ($r['open'] ?? false));

        return match (true) {
            $state === 'lost' => [$base.' bg-ui-raised text-ui-muted', $r['now'], __('lost')],
            $open => [$base.' live-open bg-lech-50 text-club dark:bg-lech-950/40', $r['now'], $r['min'] !== $r['max'] ? __('up to :max', ['max' => $r['max']]) : __('may grow')],
            (int) $r['now'] === 0 => [$base.' bg-ui-raised text-ui-muted', $r['now'], ''],
            default => [$base.' bg-good text-white', $r['now'], $live ? __('certain') : ''],
        };
    };
    // Gole i asysty wystawionych zawodników strony (już zdobyte; w trakcie meczu mogą dojść kolejne).
    $tally = function (array $side, string $key) use ($live) {
        $n = (int) array_sum(array_column($side['players'], $key));
        $more = $live && ($side['numbers']['players']['max'] ?? 0) > ($side['numbers']['players']['now'] ?? 0);

        return ['now' => $n, 'min' => $n, 'max' => $n, 'open' => $more];
    };
    // Trzy główne wiersze; atak i obronę można rozwinąć, żeby zobaczyć, za co są punkty.
    $groups = [
        [__('Tip'), $hn['tip'] ?? null, $an['tip'] ?? null, []],
        [__('Attack'), $hn['attack'] ?? null, $an['attack'] ?? null, [
            [__('Goals of players'), $tally($home, 'goals'), $tally($away, 'goals')],
            [__('Assists'), $tally($home, 'assists'), $tally($away, 'assists')],
            [__('Attack questions'), $hn['qa'] ?? null, $an['qa'] ?? null],
        ]],
        [__('Defence'), $hn['defense'] ?? null, $an['defense'] ?? null, [
            [__('Clean sheets'), $hn['clean'] ?? null, $an['clean'] ?? null],
            [__('Defence questions'), $hn['qd'] ?? null, $an['qd'] ?? null],
        ]],
    ];

    // Stany elementów: pewne, szansa (może jeszcze dać), na pewno nic, pudło.
    $chip = [
        'sure' => 'bg-good-soft text-good',
        'now' => 'live-dash bg-good-soft text-good',
        'possible' => 'live-dash bg-lech-50 text-club dark:bg-lech-950/40',
        'lost' => 'bg-ui-raised text-ui-muted',
        'miss' => 'bg-bad-soft text-bad',
        'plain' => 'bg-ui-raised text-ui-muted',
    ];
@endphp

<details @if ($open) open @endif class="group rounded-2xl border border-ui-line bg-ui-surface">
    <summary class="flex cursor-pointer list-none items-center gap-3 px-4 py-3 [&::-webkit-details-marker]:hidden">
        @if ($live && !$decided)
            <span class="live-dot size-2.5 shrink-0 rounded-full bg-red-500"></span>
        @endif
        <span class="min-w-0 flex-1">
            <span class="block truncate text-xs font-semibold uppercase tracking-wide text-ui-muted">{{ $panel['competition'] }}</span>
            <span class="block truncate font-semibold">{{ $home['name'] }} – {{ $away['name'] }}</span>
        </span>
        {{-- Stała szerokość: plakietki (wygrana, remis, porażka, przegrywa) równe i wyrównane w pionie na liście meczów --}}
        <span class="w-24 shrink-0 rounded-lg px-2 py-1 text-center {{ $tone }}">
            <span class="block font-display text-2xl font-bold leading-none tabular-nums">{{ $now[0] }}:{{ $now[1] }}</span>
            <span class="block text-[11px] font-semibold uppercase tracking-wide">{{ $verdict[1] }}</span>
        </span>
        <x-ui.icon name="chevron-down" variant="micro" class="shrink-0 opacity-70 transition group-open:rotate-180" />
    </summary>

    <div class="space-y-4 border-t border-ui-line px-4 py-4">
        {{-- Tablica: teraz i zakres, najgorzej i najlepiej --}}
        <div class="lech-banner grid grid-cols-[1fr_auto_1fr] items-center gap-x-3 gap-y-1 rounded-xl px-4 py-4 text-center">
            <span class="truncate rounded-md bg-white/15 px-2 py-1 text-sm font-semibold">{{ $home['name'] }}</span>
            <span class="text-[11px] font-semibold uppercase tracking-widest opacity-70">{{ $live ? __('now') : __('final') }}</span>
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
        <div class="grid items-start gap-4 md:grid-cols-2">
        @if ($odds && !$decided)
            <div class="space-y-2">
                <div class="flex items-end justify-between gap-2">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Chances of :team to win', ['team' => $home['name']]) }}</p>
                    <p class="font-display text-3xl font-bold leading-none tabular-nums text-good">{{ $odds['win'] }}%</p>
                </div>
                <div class="flex h-3 overflow-hidden rounded-full bg-ui-raised" role="img" aria-label="{{ __('win :win%, draw :draw%, loss :loss%', ['win' => $odds['win'], 'draw' => $odds['draw'], 'loss' => $odds['loss']]) }}">
                    <span class="bg-good" style="width: {{ $odds['win'] }}%"></span>
                    <span class="bg-ui-muted/40" style="width: {{ $odds['draw'] }}%"></span>
                    <span class="bg-bad" style="width: {{ $odds['loss'] }}%"></span>
                </div>
                <div class="flex justify-between text-xs font-semibold tabular-nums">
                    <span class="text-good">{{ $home['name'] }} {{ $odds['win'] }}%</span>
                    @if ($odds['draw'] > 0)
                        <span class="text-ui-muted">{{ __('draw') }} {{ $odds['draw'] }}%</span>
                    @endif
                    <span class="text-bad">{{ $away['name'] }} {{ $odds['loss'] }}%</span>
                </div>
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
        </div>

        {{-- Obie strony w układzie okna pojedynku: typ, punkty za typ, bonusy, skąd bramki, pytania, zawodnicy --}}
        @unless ($virtual)
            <div class="grid gap-3 sm:grid-cols-2">
                @include('partials.live-side-card', ['side' => $home, 'other' => $away, 'left' => true, 'goals' => $now[0]])
                @include('partials.live-side-card', ['side' => $away, 'other' => $home, 'left' => false, 'goals' => $now[1]])
            </div>
        @endunless

        {{-- Skąd gole: atak minus obrona rywala, na liczbach z tej chwili --}}
        @if ($virtual || $panel['tiebreak'] || ($fx['by_time'] ?? false))
        <div class="mx-auto w-full max-w-xl space-y-1 rounded-xl bg-ui-raised/60 px-3 py-2 text-sm">
            @if ($virtual)
                <p class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Where the goals come from') }}</p>
                <p>{{ __(':team: attack :attack = :goals goals', ['team' => $home['name'], 'attack' => $hn['attack']['now'] ?? 0, 'goals' => $now[0]]) }}</p>
                <p>{{ __('Lech Poznań: :lech goals of Lech (and own goals of your players :own) − your defence :defence = :goals goals', ['lech' => $lech[0], 'own' => $hn['own_goals'] ?? 0, 'defence' => $hn['defense']['now'] ?? 0, 'goals' => $now[1]]) }}</p>
            @endif
            @if ($panel['tiebreak'])
                <p class="text-ui-muted">{{ __('A draw is decided by the experience of the fielded players (:home – :away), then by who tipped first.', ['home' => number_format($home['experience'], 1, ',', ''), 'away' => number_format($away['experience'], 1, ',', '')]) }}</p>
            @endif
            @if ($fx['by_time'] ?? false)
                <p class="font-semibold">{{ __('Decided after a draw by experience or tip time.') }}</p>
            @endif
        </div>
        @endif

        {{-- Pełna rozpiska (porównanie i każdy zawodnik oraz pytanie) zwinięta: najważniejsze widać bez przewijania --}}
        <details class="group/full rounded-xl border border-ui-line" @if ($virtual) open @endif>
            <summary class="flex cursor-pointer list-none items-center justify-between gap-2 px-3 py-2 text-sm font-semibold [&::-webkit-details-marker]:hidden">
                {{ __('Full breakdown') }}
                <x-ui.icon name="chevron-down" variant="micro" class="opacity-60 transition group-open/full:rotate-180" />
            </summary>
            <div class="space-y-4 border-t border-ui-line p-3">

        {{-- Porównanie składników: lewa i prawa strona w jednym wierszu --}}
        @unless ($virtual)
            <div class="mx-auto w-full max-w-xl">
                {{-- Nazwy nad kolumnami: od razu wiadomo, czyja liczba po której stronie --}}
                <div class="grid grid-cols-[4.5rem_1fr_4.5rem] items-end gap-2 pb-1.5 text-center text-[11px] font-semibold uppercase tracking-wide text-ui-muted">
                    <span class="truncate">{{ $home['name'] }}</span>
                    <span></span>
                    <span class="truncate">{{ $away['name'] }}</span>
                </div>
                @foreach ($groups as [$label, $left, $right, $parts])
                    @php
                        [$lClass, $lNow, $lSub] = $cell($left);
                        [$rClass, $rNow, $rSub] = $cell($right);
                    @endphp
                    <details class="group/row border-t border-ui-line">
                        <summary @class(['grid grid-cols-[4.5rem_1fr_4.5rem] items-center gap-2 py-2 list-none [&::-webkit-details-marker]:hidden', 'cursor-pointer' => $parts !== []])>
                            <span class="{{ $lClass }}">{{ $lNow }}<span class="font-sans text-[11px] font-medium opacity-80">{{ $lSub }}</span></span>
                            <span class="flex items-center justify-center gap-1 text-center text-base font-bold uppercase tracking-wide">
                                {{ $label }}
                                @if ($parts !== [])
                                    <x-ui.icon name="chevron-down" variant="micro" class="shrink-0 opacity-60 transition group-open/row:rotate-180" />
                                @endif
                            </span>
                            <span class="{{ $rClass }}">{{ $rNow }}<span class="font-sans text-[11px] font-medium opacity-80">{{ $rSub }}</span></span>
                        </summary>
                        @foreach ($parts as [$partLabel, $pl, $pr])
                            @php
                                [$plClass, $plNow, $plSub] = $cell($pl);
                                [$prClass, $prNow, $prSub] = $cell($pr);
                            @endphp
                            <div class="grid grid-cols-[4.5rem_1fr_4.5rem] items-center gap-2 border-t border-dashed border-ui-line py-1.5 pl-0 [&>span:first-child]:scale-90 [&>span:last-child]:scale-90">
                                <span class="{{ $plClass }}">{{ $plNow }}<span class="font-sans text-[11px] font-medium opacity-80">{{ $plSub }}</span></span>
                                <span class="text-center text-sm font-medium text-ui-muted">{{ $partLabel }}</span>
                                <span class="{{ $prClass }}">{{ $prNow }}<span class="font-sans text-[11px] font-medium opacity-80">{{ $prSub }}</span></span>
                            </div>
                        @endforeach
                    </details>
                @endforeach
            </div>
        @endunless

        {{-- Rozpiska każdej strony --}}
        <div class="grid gap-4 {{ $virtual ? '' : 'md:grid-cols-2' }}">
            @foreach ($virtual ? [$home] : [$home, $away] as $side)
                @php
                    $n = $side['numbers'];
                @endphp
                <section class="space-y-3 rounded-xl border border-ui-line p-3">
                    <h3 class="truncate font-display text-lg font-semibold">{{ $side['name'] }}</h3>

                    {{-- Typ: kafelek z punktami (dymek: ile teraz, ile najwyżej) i trzy małe kafelki składników --}}
                    <div class="text-sm">
                        @php
                            $outlook = $n && $n['tip_score'] ? \App\Support\LiveOdds::tipOutlook([(int) $n['tip_score'][0], (int) $n['tip_score'][1]], [(int) $lech[0], (int) $lech[1]], $ended) : null;
                            $tipOpen = $outlook !== null && !$ended && $outlook['now'] !== $outlook['max'];
                            $tipTile = match (true) {
                                $outlook === null => 'bg-ui-raised text-ui-muted',
                                $tipOpen => 'live-open bg-lech-50 text-club dark:bg-lech-950/40',
                                $outlook['now'] > 0 => 'bg-good text-white',
                                default => 'bg-ui-raised text-ui-muted',
                            };
                            $tipInfo = match (true) {
                                $outlook === null => $side['bot'] ? __('Bot: random tip') : __('no tip'),
                                $tipOpen => __('Now :now, at most :max by the final whistle.', ['now' => $outlook['now'], 'max' => $outlook['max']]),
                                default => trans_choice('{0} The tip gives nothing.|{1} The tip gives :count point.|[2,*] The tip gives :count points.', $outlook['now'], ['count' => $outlook['now']]),
                            };
                        @endphp
                        <div class="flex items-center gap-2 border-b border-ui-line pb-1">
                            <span class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Tip') }}</span>
                            <span class="flex-1 truncate">
                                @if ($outlook)
                                    <b class="font-display text-base tabular-nums">{{ $lechLine($n['tip_score'][0], $n['tip_score'][1]) }}</b>
                                    <span class="text-xs text-ui-muted">{{ $ended ? __('final score :score', ['score' => $lechLine($lech[0], $lech[1])]) : __('at the current score :score', ['score' => $lechLine($lech[0], $lech[1])]) }}</span>
                                @else
                                    <span class="text-ui-muted">{{ $tipInfo }}</span>
                                @endif
                            </span>
                            <span class="relative shrink-0" x-data="{ o: false }" x-on:click.outside="o = false">
                                <button type="button" x-on:click="o = !o" class="grid h-8 min-w-9 place-items-center rounded-lg px-1.5 font-display text-base font-bold tabular-nums {{ $tipTile }}" aria-label="{{ $tipInfo }}">{{ $outlook['now'] ?? 0 }}</button>
                                <span x-show="o" x-cloak x-transition.opacity class="absolute right-0 top-full z-20 mt-1 w-60 rounded-xl bg-ui-surface p-2.5 text-xs text-ui-muted shadow-lg ring-1 ring-ui-line">{{ $tipInfo }}</span>
                            </span>
                        </div>
                        @if ($outlook)
                            {{-- Składniki typu: zielony pewny, zielony z ramką na razie, pulsująca ramka możliwy, szary już nie --}}
                            <div class="mt-1.5 grid grid-cols-3 gap-1.5 text-center text-[11px] font-semibold leading-tight">
                                @foreach (['outcome' => __('outcome'), 'diff' => __('goal difference'), 'exact' => __('exact score')] as $part => $what)
                                    @php
                                        $state = $outlook['parts'][$part];
                                        $partTile = ['sure' => 'bg-good text-white', 'now' => 'live-dash bg-good-soft text-good', 'possible' => 'live-open bg-lech-50 text-club dark:bg-lech-950/40', 'lost' => 'bg-ui-raised text-ui-muted'][$state];
                                        $mark = ['sure' => '+1', 'now' => '+1', 'possible' => '?', 'lost' => '0'][$state];
                                        $hint = ['sure' => __('certain'), 'now' => __('for now'), 'possible' => __('still possible'), 'lost' => __('no longer possible')][$state];
                                    @endphp
                                    <span class="{{ $part === 'exact' && $state === 'sure' ? 'ui-celebrate' : '' }} flex flex-col items-center rounded-lg px-1 py-1 {{ $partTile }}" title="{{ $what }}: {{ $hint }}"
                                        @if ($part === 'exact' && $state === 'sure' && ($side['user_id'] ?? null) !== null && $side['user_id'] === auth()->id()) data-celebrate="exact-{{ $side['team_id'] }}-{{ implode('-', $n['tip_score']) }}-{{ $lech[0] }}-{{ $lech[1] }}" @endif>
                                        <span class="font-display text-sm font-bold">{{ $mark }}</span>
                                        <span>{{ $what }}</span>
                                    </span>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    {{-- Skład: co pewne (gole, asysty, czyste konto po meczu), co jeszcze może przyjść, kto już nic nie da --}}
                    <div class="text-sm">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Fielded players') }}</p>
                        @php
                            // Zawodnicy wystawieni przez obie drużyny na górze, w tej samej kolejności: stoją na jednej wysokości.
                            $ordered = collect($side['players'])->sortBy(fn ($p) => in_array($p['id'], $shared, true) ? [0, $p['id']] : [1, 0], SORT_REGULAR)->values()->all();
                        @endphp
                        @forelse ($ordered as $p)
                            @php
                                $nothing = in_array($p['status'], ['absent', 'resting'], true) || ($ended && $p['status'] === 'bench');
                                $status = match (true) {
                                    $p['status'] === 'resting' => __('resting: gives nothing'),
                                    $p['status'] === 'absent' => __('not in Lech\'s squad: gives nothing'),
                                    $p['status'] === 'unknown' => __('Lech\'s squad not known yet'),
                                    $p['status'] === 'bench' => $ended ? __('did not come on') : __('bench: may still come on'),
                                    $ended => __('played'),
                                    default => __('on the pitch: may still score or assist'),
                                };
                                $keeper = in_array($p['position'], ['goalkeeper', 'defender'], true);
                                $points = $p['attack'] + $p['defense'];
                                // Może jeszcze coś dać: mecz trwa, a zawodnik gra, siedzi na ławce albo skład nieznany.
                                $open = !$ended && !$nothing && in_array($p['status'], ['played', 'bench', 'unknown'], true);
                                $tile = match (true) {
                                    $open => 'live-open bg-lech-50 text-club dark:bg-lech-950/40',
                                    $points > 0 => 'bg-good text-white',
                                    default => 'bg-ui-raised text-ui-muted',
                                };
                                $details = array_filter([
                                    $status,
                                    $p['goals'] ? __('goals: +:n', ['n' => $p['goals']]) : null,
                                    $p['assists'] ? __('assists: +:n', ['n' => $p['assists']]) : null,
                                    $p['own_goals'] ? __('own goals: +:n for the rival', ['n' => $p['own_goals']]) : null,
                                    $keeper ? match (true) {
                                        $p['clean'] === true && $ended => __('clean sheet: +:n', ['n' => $p['defense']]),
                                        $p['clean'] === true => __('clean sheet: +1 if Lech does not concede'),
                                        $p['clean'] === false => __('clean sheet lost: no defence bonus'),
                                        default => __('no defence bonus'),
                                    } : null,
                                ]);
                            @endphp
                            <div class="flex h-10 items-center gap-2 border-t border-ui-line first:border-t-0">
                                <span class="w-5 shrink-0 text-[11px] font-semibold text-ui-muted">{{ $p['position'] ? \App\Enums\PlayerPosition::from($p['position'])->short() : '' }}</span>
                                <x-match-clock :from="$p['on']" :to="$p['off'] ?? 4" :title="$status" />
                                <span class="min-w-0 flex-1 truncate {{ $nothing ? 'text-ui-muted' : 'font-medium' }}">{{ $p['name'] }}</span>
                                <span class="relative shrink-0" x-data="{ o: false }" x-on:click.outside="o = false">
                                    <button type="button" x-on:click="o = !o" class="grid h-8 min-w-9 place-items-center rounded-lg px-1.5 font-display text-base font-bold tabular-nums {{ $tile }}" aria-label="{{ implode('. ', $details) }}">{{ $points }}</button>
                                    <span x-show="o" x-cloak x-transition.opacity class="absolute right-0 top-full z-20 mt-1 w-60 space-y-0.5 rounded-xl bg-ui-surface p-2.5 text-xs shadow-lg ring-1 ring-ui-line">
                                        <b class="block text-sm">{{ $p['name'] }}</b>
                                        @foreach ($details as $line)
                                            <span class="block text-ui-muted">{{ $line }}</span>
                                        @endforeach
                                    </span>
                                </span>
                            </div>
                        @empty
                            <p class="text-ui-muted">{{ __('No fielded players.') }}</p>
                        @endforelse
                    </div>

                    {{-- Pytania po stronach: miecze i tarcza, punkty zestawu na kafelku, przy każdym pytaniu odpowiedź i wynik jedno pod drugim --}}
                    @foreach (['attack' => [__('Attack questions'), 'swords', 'qa'], 'defense' => [__('Defence questions'), 'shield', 'qd']] as $sideKey => [$title, $icon, $numKey])
                        @php
                            $list = $side['questions'][$sideKey];
                            $missed = collect($list)->contains('status', 'miss');
                            $waiting = collect($list)->where('status', 'open')->count();
                            $range = $n[$numKey] ?? null;
                            $setPoints = (int) ($range['now'] ?? 0);
                            $setTile = match (true) {
                                $missed => 'bg-bad-soft text-bad',
                                $live && $waiting > 0 => 'live-open bg-lech-50 text-club dark:bg-lech-950/40',
                                $setPoints > 0 => 'bg-good text-white',
                                default => 'bg-ui-raised text-ui-muted',
                            };
                            $setInfo = match (true) {
                                $missed => __('A miss: these questions give 0, whatever the other answers.'),
                                $waiting > 0 => __('One miss among the waiting questions wipes all of them.'),
                                $list === [] => '',
                                default => __('Every hit question gives 1 point.'),
                            };
                        @endphp
                        <div class="text-sm">
                            <div class="flex items-center gap-2 border-b border-ui-line pb-1">
                                <x-ui.icon :name="$icon" variant="micro" class="size-4 shrink-0 text-club" />
                                <span class="flex-1 text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ $title }}</span>
                                <span class="relative shrink-0" x-data="{ o: false }" x-on:click.outside="o = false">
                                    <button type="button" x-on:click="o = !o" class="grid h-8 min-w-9 place-items-center rounded-lg px-1.5 font-display text-base font-bold tabular-nums {{ $setTile }}" aria-label="{{ $setInfo }}">{{ $setPoints }}</button>
                                    @if ($setInfo !== '')
                                        <span x-show="o" x-cloak x-transition.opacity class="absolute right-0 top-full z-20 mt-1 w-60 rounded-xl bg-ui-surface p-2.5 text-xs text-ui-muted shadow-lg ring-1 ring-ui-line">{{ $setInfo }}</span>
                                    @endif
                                </span>
                            </div>
                            @forelse ($list as $q)
                                @php
                                    [$state, $label] = match (true) {
                                        $q['status'] === 'void' => ['plain', __('voided')],
                                        $q['status'] === 'miss' => ['miss', __('a miss')],
                                        $missed => ['plain', '0'],
                                        $q['status'] === 'hit' => ['sure', '+1'],
                                        default => ['possible', __('waiting')],
                                    };
                                @endphp
                                {{-- Rozstrzygnięcie na żywo (18.12.2026): gdy pytanie zmieni się z „czeka” na trafione albo pudło, wiersz miga (liveQ w app.js, live-q-* w app.css) --}}
                                <div class="flex items-center gap-2 rounded-lg border-t border-ui-line py-1.5 first:border-t-0"
                                    @if ($live) x-data="liveQ" data-key="{{ $sideKey }}-{{ md5($q['text']) }}" data-state="{{ $q['status'] }}" @if (($side['user_id'] ?? null) !== null && $side['user_id'] === auth()->id()) data-own="1" @endif @endif>
                                    <span class="min-w-0 flex-1 leading-snug">{{ $q['text'] }}</span>
                                    <span class="flex w-16 shrink-0 flex-col items-center gap-0.5 text-center">
                                        <span class="text-[11px] font-bold">{{ $q['answer'] ? __('Yes') : __('No') }}</span>
                                        <span data-q-chip class="w-full rounded-md px-1 text-[11px] font-semibold {{ $chip[$state] }}" @if ($missed && $q['status'] === 'hit') title="{{ __('hit, but wiped') }}" @endif>{{ $label }}</span>
                                    </span>
                                </div>
                            @empty
                                <p class="pt-1 text-ui-muted">{{ $side['bot'] ? __('Bots do not answer questions.') : __('no answers') }}</p>
                            @endforelse
                        </div>
                    @endforeach
                </section>
            @endforeach
        </div>
            </div>
        </details>
    </div>
</details>
