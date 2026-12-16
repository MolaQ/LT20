{{--
    Zakładka „Statystyki” profilu drużyny (16.12.2026). Rekordy i najlepsze miejsca widzi każdy; postęp sezonu na tle
    wszystkich, percentyle, nawyki typowania i rywali właściciel widzi zawsze, a cudze tylko z premium.
    Parametry: $stats (computed teamStats z ⚡team-profile), $teamName, $user.
    Kolory z tokenów motywu (ui-*, club, gold, good, bad), więc działa w jasnym i ciemnym.
--}}
@php
    $records = $stats['records'];
    $all = $stats['history']['records'];
    $places = $stats['history']['competitions'];
    $mine = $stats['season']['mine'] ?? null;
    $full = $stats['full'];
    $recordTiles = [
        ['win', __('Biggest win'), 'trophy', 'text-good bg-good/15 ring-good/25'],
        ['goals', __('Most goals in a match'), 'fire', 'text-gold bg-gold/15 ring-gold/25'],
        ['scored', __('Most goals scored'), 'bolt', 'text-club bg-club/15 ring-club/25'],
        ['defeat', __('Heaviest defeat'), 'x-circle', 'text-bad bg-bad/15 ring-bad/25'],
    ];
    $played = max(1, $all['played']);
@endphp

<div class="flex flex-col gap-4">
    {{-- Rekordy wszech czasów --}}
    <x-stats.card icon="star" :title="__('All-time records')" :hint="__('The best and the worst moments of :team in all seasons and competitions.', ['team' => $teamName])">
        @if ($all['played'] === 0)
            <p class="text-sm text-ui-muted">{{ __('Records appear after the first settled match.') }}</p>
        @else
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                @foreach ($recordTiles as [$key, $label, $icon, $tone])
                    @php $r = $records[$key] ?? null; @endphp
                    <div class="flex flex-col gap-2 rounded-2xl border border-ui-line bg-ui-raised/40 p-4">
                        <div class="flex items-center gap-2">
                            <span class="{{ $tone }} grid size-8 shrink-0 place-items-center rounded-lg ring-1"><x-ui.icon :name="$icon" variant="mini" class="size-4" /></span>
                            <span class="text-[11px] font-bold uppercase tracking-wider text-ui-muted">{{ $label }}</span>
                        </div>
                        @if ($r)
                            <p class="font-display text-4xl font-bold leading-none tabular-nums">{{ $r['mine'] }}<span class="text-ui-muted">:</span>{{ $r['theirs'] }}</p>
                            <div class="min-w-0 text-sm">
                                <p class="flex min-w-0 items-center gap-1.5 font-semibold">
                                    <span class="shrink-0 text-ui-muted">{{ __('vs') }}</span>
                                    @if ($r['rival_user'])
                                        <x-crest :user-id="$r['rival_user']" :size="16" class="shrink-0" />
                                        <a href="{{ route('team.show', $r['rival_user']) }}" wire:navigate class="truncate hover:text-club hover:underline">{{ $r['rival'] }}</a>
                                    @else
                                        <span class="{{ $r['rival_bot'] ? 'italic' : '' }} truncate">{{ $r['rival'] }}</span>
                                    @endif
                                </p>
                                <p class="truncate text-xs text-ui-muted">{{ $r['competition'] }} · {{ $r['season'] }} · {{ __('MD :number', ['number' => $r['round']]) }}</p>
                            </div>
                        @else
                            <p class="font-display text-4xl font-bold leading-none text-ui-muted">–</p>
                            <p class="text-xs text-ui-muted">{{ __('Not yet.') }}</p>
                        @endif
                    </div>
                @endforeach
            </div>

            {{-- Bilans wszech czasów i serie --}}
            <div class="grid gap-3 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
                <div class="rounded-2xl border border-ui-line p-4">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-ui-muted">{{ __('All-time record') }}</p>
                        <p class="text-sm text-ui-muted">{{ trans_choice(':count match|:count matches', $all['played'], ['count' => $all['played']]) }} · {{ __('goals :for::against', ['for' => $all['for'], 'against' => $all['against']]) }}</p>
                    </div>
                    <div class="mt-3 grid grid-cols-3 gap-2 text-center">
                        @foreach ([[$all['won'], __('wins'), 'text-good'], [$all['drawn'], __('draws'), 'text-ui-muted'], [$all['lost'], __('defeats'), 'text-bad']] as [$value, $label, $tone])
                            <div class="rounded-xl bg-ui-raised px-2 py-2.5">
                                <b class="{{ $tone }} block font-display text-3xl leading-none tabular-nums">{{ $value }}</b>
                                <span class="mt-1 block text-[11px] text-ui-muted">{{ $label }}</span>
                            </div>
                        @endforeach
                    </div>
                    <div class="mt-3 flex h-2.5 overflow-hidden rounded-full bg-ui-raised">
                        <div class="h-full bg-good" style="width: {{ round($all['won'] / $played * 100, 1) }}%"></div>
                        <div class="h-full bg-zinc-400 dark:bg-zinc-500" style="width: {{ round($all['drawn'] / $played * 100, 1) }}%"></div>
                        <div class="h-full bg-bad" style="width: {{ round($all['lost'] / $played * 100, 1) }}%"></div>
                    </div>
                    @if ($all['form'] !== [])
                        <div class="mt-3 flex items-center gap-1.5">
                            <span class="me-1 text-[11px] font-bold uppercase tracking-wider text-ui-muted">{{ __('Form') }}</span>
                            @foreach ($all['form'] as $outcome)
                                <span @class(['grid size-6 place-items-center rounded-md text-[11px] font-black', 'bg-good text-white' => $outcome === 'W', 'bg-zinc-400 text-white dark:bg-zinc-500' => $outcome === 'D', 'bg-bad text-white' => $outcome === 'L'])>{{ ['W' => __('W'), 'D' => __('D'), 'L' => __('L')][$outcome] }}</span>
                            @endforeach
                        </div>
                    @endif
                </div>
                <div class="grid grid-cols-2 gap-2">
                    @foreach (array_filter([
                        [$all['wins_best'], __('longest winning run'), 'fire', 'text-good'],
                        [$all['unbeaten_best'], __('longest unbeaten run'), 'shield-check', 'text-club'],
                        $mine ? [$mine['outcome_streak_best'], __('outcomes hit in a row'), 'check-circle', 'text-gold'] : null,
                        $mine && $mine['best_matchday'] ? [$mine['best_matchday']['points'].' '.__('pts'), __('best matchday this season (MD :number)', ['number' => $mine['best_matchday']['number']]), 'star', 'text-gold'] : null,
                        $stats['best_season'] ? [$stats['best_season']['points'].' '.__('pts'), __('best season: :season', ['season' => $stats['best_season']['season']?->title]), 'calendar-days', 'text-club'] : null,
                        [$all['record_goals'], __('most goals in one match'), 'bolt', 'text-gold'],
                    ]) as [$value, $label, $icon, $tone])
                        <div class="flex items-center gap-3 rounded-xl border border-ui-line px-3 py-2.5">
                            <x-ui.icon :name="$icon" variant="mini" class="{{ $tone }} size-5 shrink-0" />
                            <div class="min-w-0">
                                <b class="block font-display text-xl leading-none tabular-nums">{{ $value }}</b>
                                <span class="line-clamp-2 block text-[11px] leading-tight text-ui-muted" title="{{ $label }}">{{ $label }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </x-stats.card>

    {{-- Najlepsze miejsca w rozgrywkach (zakończone sezony) --}}
    <x-stats.card icon="trophy" :title="__('Best places')" :hint="__('The best final place in every competition, from finished seasons.')">
        @if ($places === [])
            <p class="text-sm text-ui-muted">{{ __('Best places appear after the first finished season.') }}</p>
        @else
            <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($places as $place)
                    @php $c = \App\Support\CompetitionColors::for($place['key']); @endphp
                    <div class="flex items-center gap-3 rounded-xl px-3 py-2.5 shadow-sm" style="background: linear-gradient(120deg, {{ $c['bg1'] }}, {{ $c['bg2'] }}); color: {{ $c['ink'] }};">
                        <span class="grid size-11 shrink-0 place-items-center rounded-full bg-black/20 font-display text-xl font-bold tabular-nums ring-1 ring-white/20" style="color: {{ $place['best'] === 1 ? $c['accent'] : 'inherit' }}">{{ $place['best'] }}.</span>
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-semibold">{{ $place['label'] }}</p>
                            <p class="text-xs opacity-80">{{ trans_choice(':count season|:count seasons', $place['seasons'], ['count' => $place['seasons']]) }} · {{ __(':won wins', ['won' => $place['won']]) }}</p>
                        </div>
                        @if ($place['titles'] > 0)
                            <span class="flex shrink-0 items-center gap-1 text-sm font-bold" title="{{ __('Titles') }}"><x-ui.icon name="trophy" variant="mini" class="size-4" style="color: {{ $c['accent'] }}" />×{{ $place['titles'] }}</span>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </x-stats.card>

    {{-- Rozgrywki sezon po sezonie: wynik, bilans, mecze i link do wyników, każda karta z obrazkiem na sociale --}}
    @foreach ($stats['journey'] as $slot => $comp)
        @php $c = \App\Support\CompetitionColors::for($comp['trophy']); @endphp
        <section data-share-target class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm" wire:key="journey-{{ $slot }}">
            <header class="flex items-center gap-3 px-4 py-3 sm:px-5" style="background: linear-gradient(120deg, {{ $c['bg1'] }}, {{ $c['bg2'] }}); color: {{ $c['ink'] }};">
                @if (isset($stats['icons'][$comp['trophy']]))
                    <img loading="lazy" src="{{ $stats['icons'][$comp['trophy']] }}" alt="" class="size-10 shrink-0 object-contain drop-shadow">
                @else
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-black/20"><x-ui.icon name="trophy" class="size-5" style="color: {{ $c['accent'] }}" /></span>
                @endif
                <div class="min-w-0 flex-1">
                    <h2 class="truncate font-display text-lg font-bold leading-tight">{{ $comp['label'] }}</h2>
                    <p class="text-xs opacity-80">{{ $teamName }} · {{ trans_choice(':count season|:count seasons', count($comp['seasons']), ['count' => count($comp['seasons'])]) }}@if ($comp['titles'] > 0) · {{ trans_choice(':count title|:count titles', $comp['titles'], ['count' => $comp['titles']]) }}@endif</p>
                </div>
                @if ($comp['titles'] > 0)
                    <span class="flex shrink-0 items-center gap-1 font-display text-2xl font-bold" style="color: {{ $c['accent'] }}"><x-ui.icon name="trophy" class="size-6" />×{{ $comp['titles'] }}</span>
                @endif
                <x-share-image :title="$comp['label'].' · '.$teamName" />
            </header>
            <ol class="divide-y divide-ui-line/70">
                @foreach ($comp['seasons'] as $i => $row)
                    <li x-data="{ open: {{ $i === 0 ? 'true' : 'false' }} }" class="px-4 py-3 sm:px-5" wire:key="journey-{{ $slot }}-{{ $i }}">
                        <div class="flex items-start gap-3">
                            <button type="button" x-on:click="open = ! open" class="flex min-w-0 flex-1 items-start gap-2 text-left">
                                <x-ui.icon name="chevron-right" variant="micro" class="mt-0.5 size-4 shrink-0 text-ui-muted transition" x-bind:class="open && 'rotate-90'" />
                                <span class="min-w-0">
                                    <span class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <span class="whitespace-nowrap font-semibold">{{ $row['season'] }}</span>
                                        @if ($row['current'])<span class="rounded-full bg-club/15 px-2 py-0.5 text-[11px] font-bold uppercase text-club">{{ __('now') }}</span>@endif
                                    </span>
                                    <span class="block truncate text-xs text-ui-muted">{{ $row['name'] }}</span>
                                </span>
                            </button>
                            <div class="flex shrink-0 flex-col items-end gap-1.5">
                                <span @class([
                                    'inline-flex max-w-44 items-center gap-1 truncate rounded-full px-2.5 py-1 text-xs font-bold',
                                    'bg-gold text-black' => $row['winner'],
                                    'bg-bad-soft text-bad' => ! $row['winner'] && $row['out'],
                                    'bg-ui-raised' => ! $row['winner'] && ! $row['out'],
                                ])>@if ($row['winner'])<x-ui.icon name="trophy" variant="micro" />@endif{{ $row['status'] }}</span>
                                <span class="flex items-center gap-3">
                                    <span class="text-xs font-bold tabular-nums"><span class="text-good">{{ $row['won'] }}</span>–<span class="text-ui-muted">{{ $row['drawn'] }}</span>–<span class="text-bad">{{ $row['lost'] }}</span></span>
                                    <a href="{{ $row['url'] }}" wire:navigate class="inline-flex items-center gap-1 text-xs font-semibold text-club hover:underline">{{ __('Results') }}<x-ui.icon name="arrow-right" variant="micro" /></a>
                                </span>
                            </div>
                        </div>
                        <div x-show="open" x-collapse class="mt-2.5 ps-7">
                            @if ($row['matches'] === [])
                                <p class="text-xs text-ui-muted">{{ __('No matches played yet.') }}</p>
                            @else
                                {{-- Mecze (16.12.2026): równe wiersze w siatce, każdy prowadzi do pełnego widoku pojedynku --}}
                                <div class="grid gap-1.5 sm:grid-cols-2">
                                    @foreach ($row['matches'] as $m)
                                        <a href="{{ route('live-duel', $m['fixture_id']) }}" wire:navigate
                                            class="group/match flex h-10 items-center gap-2 rounded-xl border border-ui-line bg-ui-surface pe-2 ps-1.5 text-xs shadow-sm transition hover:-translate-y-px hover:border-club/50 hover:shadow-md">
                                            <span @class(['grid size-7 shrink-0 place-items-center rounded-lg text-[11px] font-black text-white shadow-sm', 'bg-good' => $m['outcome'] === 'W', 'bg-zinc-400 dark:bg-zinc-500' => $m['outcome'] === 'D', 'bg-bad' => $m['outcome'] === 'L'])>{{ ['W' => __('W'), 'D' => __('D'), 'L' => __('L')][$m['outcome']] ?? '–' }}</span>
                                            <span class="w-9 shrink-0 text-[11px] font-bold uppercase tracking-wide text-ui-muted">{{ __('MD :number', ['number' => $m['round']]) }}</span>
                                            <span class="min-w-0 flex-1 truncate font-semibold text-ui-ink">{{ $m['rival'] }}</span>
                                            <b class="shrink-0 font-display text-sm tabular-nums">{{ $m['score'] }}</b>
                                            <x-ui.icon name="chevron-right" variant="micro" class="shrink-0 text-ui-muted transition group-hover/match:translate-x-0.5 group-hover/match:text-club" />
                                        </a>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>
        </section>
    @endforeach

    @if (! $full)
        <x-premium-lock :title="__('Compared with everyone')" :text="__('With premium you also see how other teams do against all players: season progress, percentiles, tipping habits and their most frequent rivals.')" />
    @else
        {{-- Postęp sezonu na tle średniej wszystkich graczy --}}
        @php
            $progress = $stats['progress'] ?? [];
            $peak = max(1, ...array_map(fn ($r) => max((int) $r['mine'], (float) $r['average']), $progress ?: [['mine' => 0, 'average' => 0]]));
            $above = count(array_filter($progress, fn ($r) => $r['mine'] !== null && $r['mine'] > $r['average']));
        @endphp
        <x-stats.card icon="chart-bar" :title="__('Season progress')" :hint="__('Tip points in every matchday compared with the average of all players.')">
            @if ($progress === [])
                <p class="text-sm text-ui-muted">{{ __('Charts appear after the first settled matchday.') }}</p>
            @else
                <p class="text-sm"><b class="text-club">{{ $above }}</b> <span class="text-ui-muted">{{ trans_choice('of :count matchday above the average|of :count matchdays above the average|of :count matchdays above the average', count($progress), ['count' => count($progress)]) }}</span></p>
                <div class="relative h-48 rounded-xl px-2 pt-4 sm:h-56"
                    style="background-image: repeating-linear-gradient(to top, var(--ui-line) 0 1px, transparent 1px 25%); background-position: 0 1rem;">
                    <div class="flex h-full items-end justify-center gap-2 sm:gap-3">
                        @foreach ($progress as $row)
                            <div class="flex h-full w-full max-w-16 flex-col items-center justify-end gap-1" wire:key="prog-{{ $row['number'] }}"
                                title="{{ __('MD :number', ['number' => $row['number']]) }}: {{ $row['mine'] ?? '–' }} · {{ __('average') }} {{ number_format($row['average'], 1, ',', '') }}">
                                <span class="ui-num text-xs font-bold {{ $row['mine'] !== null && $row['mine'] > $row['average'] ? 'text-good' : 'text-ui-muted' }}">{{ $row['mine'] ?? '–' }}</span>
                                <div class="flex h-full w-full items-end justify-center gap-0.5">
                                    <div class="w-1/2 rounded-t-md bg-club shadow-sm" style="height: {{ round(((int) $row['mine']) / $peak * 100) }}%"></div>
                                    <div class="w-1/2 rounded-t-md bg-zinc-300 dark:bg-zinc-600" style="height: {{ round($row['average'] / $peak * 100) }}%"></div>
                                </div>
                                <span class="text-[11px] text-ui-muted">{{ $row['number'] }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="flex flex-wrap items-center justify-center gap-x-4 gap-y-1 text-xs text-ui-muted">
                    <span class="inline-flex items-center gap-1.5"><span class="inline-block size-2.5 rounded-sm bg-club"></span>{{ $teamName }}</span>
                    <span class="inline-flex items-center gap-1.5"><span class="inline-block size-2.5 rounded-sm bg-zinc-300 dark:bg-zinc-600"></span>{{ __('average of all players') }}</span>
                </div>
            @endif
        </x-stats.card>

        <div class="grid items-start gap-4 lg:grid-cols-2">
            {{-- Na tle wszystkich: percentyle --}}
            @php
                $pct = $stats['percentiles'] ?? [];
                $avg = $stats['season']['average'] ?? [];
                $fmt = fn ($v, int $d = 1) => $v === null ? '–' : number_format((float) $v, $d, ',', ' ');
                $metrics = [
                    ['tip_points', __('Tip points'), (string) ($mine['tip_points'] ?? '–'), $fmt($avg['tip_points'] ?? null)],
                    ['accuracy', __('Correct outcomes'), $mine && $mine['accuracy'] !== null ? $mine['accuracy'].'%' : '–', $fmt($avg['accuracy'] ?? null, 0).'%'],
                    ['exact', __('Exact scores'), (string) ($mine['exact'] ?? '–'), $fmt($avg['exact'] ?? null)],
                    ['avg_tip', __('Points per tip'), $fmt($mine['avg_tip'] ?? null, 2), $fmt($avg['avg_tip'] ?? null, 2)],
                    ['win_ratio', __('Matches won'), $mine && $mine['win_ratio'] !== null ? round($mine['win_ratio'] * 100).'%' : '–', isset($avg['win_ratio']) ? round($avg['win_ratio'] * 100).'%' : '–'],
                    ['outcome_streak_best', __('Best outcome streak'), (string) ($mine['outcome_streak_best'] ?? '–'), $fmt($avg['outcome_streak_best'] ?? null)],
                ];
            @endphp
            <x-stats.card icon="users" :title="__('Compared with everyone')" :hint="__('This season: better than what share of all players.')">
                @if ($pct === [])
                    <p class="text-sm text-ui-muted">{{ __('Charts appear after the first settled matchday.') }}</p>
                @else
                    @if (($rank = $stats['season']['rank'] ?? null))
                        <div class="flex items-center gap-3 rounded-xl bg-club px-4 py-3 text-club-ink shadow-sm">
                            <span class="font-display text-4xl font-bold leading-none tabular-nums">{{ $rank['place'] }}.</span>
                            <span class="text-sm leading-tight opacity-90">{{ __('place of :count players in tip points this season', ['count' => $rank['count']]) }}</span>
                        </div>
                    @endif
                    <div class="space-y-3">
                        @foreach ($metrics as [$key, $label, $value, $average])
                            @php $p = $pct[$key] ?? null; @endphp
                            <div>
                                <div class="flex items-baseline justify-between gap-2 text-sm">
                                    <span class="truncate font-semibold">{{ $label }} <b class="ui-num ms-1 text-club">{{ $value }}</b></span>
                                    <span class="shrink-0 text-xs text-ui-muted">{{ __('avg :value', ['value' => $average]) }}</span>
                                </div>
                                <div class="mt-1 flex items-center gap-2">
                                    <div class="h-2 flex-1 overflow-hidden rounded-full bg-ui-raised">
                                        <div @class(['h-full rounded-full', 'bg-good' => $p !== null && $p >= 66, 'bg-gold' => $p !== null && $p >= 33 && $p < 66, 'bg-bad' => $p !== null && $p < 33]) style="width: {{ max(3, (int) $p) }}%"></div>
                                    </div>
                                    <span class="w-28 shrink-0 text-right text-xs font-bold tabular-nums">{{ $p === null ? '–' : __('better than :n%', ['n' => $p]) }}</span>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-stats.card>

            {{-- Nawyki typowania --}}
            @php
                $fav = $stats['favourites'] ?? ['mine' => null, 'all' => null];
                $optimism = $mine['optimism'] ?? null;
            @endphp
            <x-stats.card icon="light-bulb" :title="__('Tipping habits')" :hint="__('How :team tips compared with all players.', ['team' => $teamName])">
                <div class="grid grid-cols-2 gap-2">
                    <div class="rounded-xl bg-club/10 p-3 ring-1 ring-club/20">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-ui-muted">{{ __('Favourite tip') }}</p>
                        <p class="mt-1 font-display text-3xl font-bold leading-none text-club">{{ $fav['mine']['score'] ?? '–' }}</p>
                        @if ($fav['mine'])
                            <p class="mt-1 text-xs text-ui-muted">{{ __(':n of :total tips', ['n' => $fav['mine']['count'], 'total' => $fav['mine']['total']]) }}</p>
                        @endif
                    </div>
                    <div class="rounded-xl bg-ui-raised p-3">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-ui-muted">{{ __('Everyone\'s favourite') }}</p>
                        <p class="mt-1 font-display text-3xl font-bold leading-none">{{ $fav['all']['score'] ?? '–' }}</p>
                        @if ($fav['all'])
                            <p class="mt-1 text-xs text-ui-muted">{{ $fav['all']['total'] > 0 ? round($fav['all']['count'] / $fav['all']['total'] * 100) : 0 }}% {{ __('of all tips') }}</p>
                        @endif
                    </div>
                </div>
                <div class="space-y-2.5 text-sm">
                    @foreach ([
                        ['sparkles', __('Optimism'), $optimism === null ? '–' : (($optimism > 0 ? '+' : '').number_format($optimism, 2, ',', '')), $optimism === null ? '' : ($optimism > 0.2 ? __('tips more goals than are scored') : ($optimism < -0.2 ? __('tips fewer goals than are scored') : __('tips about as many goals as are scored')))],
                        ['clock', __('Tipping ahead'), \App\Support\PlayerStats::formatLead($mine['lead_minutes'] ?? null), __('average before kick-off')],
                        ['check-circle', __('Tips given'), $mine && $mine['tips_ratio'] !== null ? round($mine['tips_ratio'] * 100).'%' : '–', trans_choice(':count matchday without a tip|:count matchdays without a tip|:count matchdays without a tip', (int) ($mine['missing'] ?? 0), ['count' => (int) ($mine['missing'] ?? 0)])],
                    ] as [$icon, $label, $value, $note])
                        <div class="flex items-center gap-3 rounded-xl border border-ui-line px-3 py-2.5">
                            <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-club/10 text-club"><x-ui.icon :name="$icon" variant="mini" class="size-4" /></span>
                            <div class="min-w-0 flex-1">
                                <p class="font-semibold">{{ $label }}</p>
                                <p class="truncate text-xs text-ui-muted">{{ $note }}</p>
                            </div>
                            <b class="ui-num shrink-0 font-display text-xl">{{ $value }}</b>
                        </div>
                    @endforeach
                </div>
            </x-stats.card>
        </div>

        {{-- Najczęstsi rywale --}}
        <x-stats.card icon="scale" :title="__('Most frequent rivals')" :hint="__('Head-to-head record with other players in all seasons and competitions.')">
            @if (($stats['rivals'] ?? []) === [])
                <p class="text-sm text-ui-muted">{{ __('No matches against other players yet.') }}</p>
            @else
                <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($stats['rivals'] as $rival)
                        <div x-data="{ open: false }" data-share-target class="flex flex-col gap-2 rounded-xl border border-ui-line bg-ui-surface p-3 transition hover:border-club/50" wire:key="rival-{{ $rival['user_id'] }}">
                            <div class="flex min-w-0 items-center gap-2.5">
                                <x-crest :user-id="$rival['user_id']" :size="28" class="shrink-0" />
                                <a href="{{ $rival['url'] }}" wire:navigate class="min-w-0 flex-1 truncate font-semibold hover:text-club hover:underline">{{ $rival['name'] }}</a>
                                <x-share-image :title="$teamName.' vs '.$rival['name']" />
                            </div>
                            <button type="button" x-on:click="open = ! open" class="flex flex-col gap-2 text-left">
                                <span class="grid grid-cols-4 gap-1 text-center">
                                    @foreach ([[$rival['played'], __('matches'), ''], [$rival['won'], __('wins'), 'text-good'], [$rival['drawn'], __('draws'), 'text-ui-muted'], [$rival['lost'], __('defeats'), 'text-bad']] as [$value, $label, $tone])
                                        <span class="rounded-lg bg-ui-raised py-1.5"><b class="{{ $tone }} block font-display text-lg leading-none tabular-nums">{{ $value }}</b><span class="text-[11px] text-ui-muted">{{ $label }}</span></span>
                                    @endforeach
                                </span>
                                <span class="flex h-2 overflow-hidden rounded-full bg-ui-raised">
                                    <span class="h-full bg-good" style="width: {{ round($rival['won'] / max(1, $rival['played']) * 100, 1) }}%"></span>
                                    <span class="h-full bg-zinc-400 dark:bg-zinc-500" style="width: {{ round($rival['drawn'] / max(1, $rival['played']) * 100, 1) }}%"></span>
                                    <span class="h-full bg-bad" style="width: {{ round($rival['lost'] / max(1, $rival['played']) * 100, 1) }}%"></span>
                                </span>
                                <span class="flex items-center justify-between text-xs text-ui-muted">
                                    <span>{{ __('goals :for::against', ['for' => $rival['for'], 'against' => $rival['against']]) }}</span>
                                    <span class="inline-flex items-center gap-1 font-semibold text-club">{{ __('Matches') }}<x-ui.icon name="chevron-down" variant="micro" class="transition" x-bind:class="open && 'rotate-180'" /></span>
                                </span>
                            </button>
                            <ul x-show="open" x-collapse class="space-y-1 border-t border-ui-line pt-2">
                                @foreach ($rival['matches'] as $m)
                                    <li>
                                        <a href="{{ isset($m['fixture']) ? route('live-duel', $m['fixture']) : '#' }}" wire:navigate
                                            class="group/match -mx-1.5 flex h-8 items-center gap-2 rounded-lg px-1.5 text-xs transition hover:bg-ui-raised">
                                            <span @class(['grid size-5 shrink-0 place-items-center rounded font-black text-white', 'bg-good' => $m['outcome'] === 'W', 'bg-zinc-400 dark:bg-zinc-500' => $m['outcome'] === 'D', 'bg-bad' => $m['outcome'] === 'L'])>{{ ['W' => __('W'), 'D' => __('D'), 'L' => __('L')][$m['outcome']] }}</span>
                                            <b class="w-9 shrink-0 tabular-nums">{{ $m['mine'] }}:{{ $m['theirs'] }}</b>
                                            <span class="min-w-0 flex-1 truncate text-ui-muted">{{ $m['competition'] }} · {{ $m['season'] }} · {{ __('MD :number', ['number' => $m['round']]) }}</span>
                                            <x-ui.icon name="chevron-right" variant="micro" class="shrink-0 text-ui-muted transition group-hover/match:translate-x-0.5 group-hover/match:text-club" />
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-stats.card>
    @endif
</div>
