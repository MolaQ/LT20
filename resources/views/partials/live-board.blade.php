{{--
    Tablica „Na żywo” (04.12.2026): kafelek meczu Lecha z przewijanymi zmianami i kafelek na każdy pojedynek zespołu gracza,
    w barwach rozgrywek. Na laptopie 3 kolumny, na telefonie 2. Kafelki można przestawiać („Układaj”: przeciąganie albo
    strzałki), kolejność zostaje w przeglądarce. Kliknięty kafelek otwiera okno z obiema stronami, odpowiedziami i wykresem
    szans. Zmiana w pojedynku (gol, pytanie) miga na kafelku (liveTile w app.js, klasy live-flash-* w app.css).
    Parametry: $data (LiveTeam::view), $lech ([gole Lecha, rywala]), $live, $ended.
--}}
@php
    $panels = $data['panels'];
    $lechHome = (bool) $data['matchday']->is_home;
    $keys = array_merge(['lech'], array_map(fn ($p) => (string) $p['key'], $panels));
    // Pytania strony w formacie x-question-sides / x-question-results.
    $questions = function (array $side): array {
        $items = [];
        foreach (['attack', 'defense'] as $sideKey) {
            foreach ($side['questions'][$sideKey] ?? [] as $q) {
                $items[] = [
                    'text' => $q['text'],
                    'answer' => $q['answer'],
                    'side' => $sideKey,
                    'correct' => match ($q['status']) { 'hit' => $q['answer'], 'miss' => !$q['answer'], default => null },
                    'result' => match ($q['status']) { 'open' => 'pending', default => $q['status'] },
                ];
            }
        }

        return [
            'items' => $items,
            'total' => count($items),
            'answered' => count($items),
            'attack' => count($side['questions']['attack'] ?? []),
            'defense' => count($side['questions']['defense'] ?? []),
            'attack_missed' => collect($side['questions']['attack'] ?? [])->contains('status', 'miss'),
            'defense_missed' => collect($side['questions']['defense'] ?? [])->contains('status', 'miss'),
        ];
    };
    // Zmiany ze wszystkich pojedynków, najnowsze najpierw (bez punktu startowego).
    $feed = collect($panels)->flatMap(fn ($p) => collect(array_slice($p['history'] ?? [], 1))->map(fn ($row) => [
        'at' => $row['at'], 'label' => $row['label'], 'competition' => $p['competition'], 'trophy' => $p['trophy'] ?? null,
    ]))->sortByDesc('at')->unique(fn ($row) => $row['competition'].$row['label'])->take(6)->values()->all();
@endphp

<div x-data="liveBoard(@js($keys))" class="space-y-2" @keydown.escape.window="open = null">
    <div class="flex items-center justify-end gap-2">
        <button type="button" @click="arranging = !arranging" class="rounded-lg border border-ui-line px-2.5 py-1 text-xs font-semibold"
            :class="arranging ? 'bg-club text-club-ink border-club' : 'bg-ui-surface text-ui-muted hover:text-ui-ink'">
            <span x-text="arranging ? @js(__('Done')) : @js(__('Arrange'))">{{ __('Arrange') }}</span>
        </button>
    </div>

    <div class="grid grid-cols-2 gap-2 lg:grid-cols-3">
        {{-- Mecz Lecha i przewijane zmiany z pojedynków --}}
        <div wire:key="tile-lech" :style="{ order: pos('lech') }" :draggable="arranging" @dragstart="dragging = 'lech'" @dragover.prevent @drop.prevent="drop('lech')"
            :class="arranging && 'live-wobble cursor-grab'"
            class="col-span-2 flex flex-col overflow-hidden rounded-2xl border border-ui-line bg-ui-surface lg:col-span-1">
            <div class="grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-2 px-3 pt-3">
                <span class="truncate text-sm font-bold">{{ $lechHome ? 'Lech Poznań' : $data['matchday']->opponent }}</span>
                <span class="font-display text-4xl font-bold leading-none tabular-nums">{{ \App\Support\ScoreLine::format($lechHome, $lech[0], $lech[1]) }}</span>
                <span class="truncate text-right text-sm font-bold">{{ $lechHome ? $data['matchday']->opponent : 'Lech Poznań' }}</span>
            </div>
            <p @class(['pb-2 pt-1 text-center text-xs font-bold', 'text-bad' => $live, 'text-ui-muted' => !$live])>
                @if ($live)
                    <span class="mr-1 inline-block size-1.5 animate-pulse rounded-full bg-bad align-middle"></span>{{ __('LIVE') }} · {{ \App\Support\LiveScore::phaseLabel($data['snapshot']['phase']) }}<x-live-minute :matchday="$data['matchday']" prefix=" · " />
                @else
                    {{ __('Matchday :n', ['n' => $data['matchday']->number]) }} · {{ __('final results') }}
                @endif
            </p>
            <div class="flex-1 space-y-1.5 border-t border-ui-line px-3 py-2">
                @if ($feed === [])
                    <p class="text-xs text-ui-muted">{{ __('Changes in your games show up here.') }}</p>
                @else
                    {{-- Wpisy jeden na drugim (jedna komórka siatki): przy zmianie wpisu nic nie skacze, tylko się przenika --}}
                    <div x-ref="feed" class="grid min-h-11">
                        @foreach ($feed as $i => $row)
                            <div x-show="spot === {{ $i }}" @if ($i > 0) x-cloak @endif x-transition.opacity.duration.500ms
                                @class(['col-start-1 row-start-1 flex min-h-11 items-center gap-2 rounded-lg px-2 py-1.5', 'comp-chip' => $row['trophy'], 'bg-ui-raised' => !$row['trophy']])
                                @if ($row['trophy']) style="{{ \App\Support\CompetitionColors::style($row['trophy']) }}" @endif>
                                <span class="shrink-0 text-[11px] font-bold opacity-90">{{ $row['competition'] }}</span>
                                <span class="min-w-0 flex-1 text-xs font-semibold" style="color: var(--c-ink, inherit)">{{ $row['label'] }}</span>
                            </div>
                        @endforeach
                    </div>
                    <ul class="hidden space-y-0.5 text-[11px] text-ui-muted lg:block">
                        @foreach (array_slice($feed, 0, 4) as $row)
                            <li class="flex items-center gap-1.5 truncate">
                                <span @class(['size-2 shrink-0 rounded-sm', 'comp-badge !border' => $row['trophy'], 'bg-club' => !$row['trophy']])
                                    @if ($row['trophy']) style="{{ \App\Support\CompetitionColors::style($row['trophy']) }}" @endif></span>
                                <span class="truncate">{{ $row['competition'] }}: {{ $row['label'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
            <div x-show="arranging" x-cloak class="flex justify-between border-t border-ui-line px-2 py-1">
                <button type="button" @click.stop="move('lech', -1)" class="px-2 text-ui-muted" aria-label="{{ __('Move left') }}">◀</button>
                <button type="button" @click.stop="move('lech', 1)" class="px-2 text-ui-muted" aria-label="{{ __('Move right') }}">▶</button>
            </div>
        </div>

        @foreach ($panels as $panel)
            @php
                $key = (string) $panel['key'];
                $fx = $panel['fixture'];
                $now = [(int) $fx['home']['now'], (int) $fx['away']['now']];
                $odds = $panel['odds'] ?? null;
                $decided = $fx['decided'] ?? false;
                $sides = ['home' => $panel['home'], 'away' => $panel['away']];
                $infos = array_map(fn ($s) => ($s['virtual'] ?? false) ? null : $questions($s), $sides);
                $hits = array_sum(array_map(fn ($info) => $info ? collect($info['items'])->where('result', 'hit')->count() : 0, $infos));
                $misses = array_sum(array_map(fn ($info) => $info ? collect($info['items'])->where('result', 'miss')->count() : 0, $infos));
                $history = $panel['history'] ?? [];
                $last = count($history) > 1 ? $history[count($history) - 1]['label'] : null;
                $trophy = $panel['trophy'] ?? null;
            @endphp
            <div wire:key="tile-{{ $key }}" x-data="liveTile" data-sig="{{ $now[0] }}:{{ $now[1] }}|{{ $hits }}|{{ $misses }}"
                :style="{ order: pos(@js($key)) }" :draggable="arranging" @dragstart="dragging = @js($key)" @dragover.prevent @drop.prevent="drop(@js($key))"
                @click="arranging || (open = @js($key))" :class="arranging ? 'live-wobble cursor-grab' : 'cursor-pointer'"
                class="relative flex flex-col overflow-hidden rounded-2xl border border-ui-line bg-ui-surface transition hover:border-club/50">
                <div @class(['flex items-center justify-between gap-2 px-3 py-1.5 text-xs font-semibold', 'comp-banner !rounded-none !border-x-0 !border-t-0 !shadow-none' => $trophy, 'bg-club text-club-ink' => !$trophy])
                    @if ($trophy) style="{{ \App\Support\CompetitionColors::style($trophy) }}" @endif>
                    <span class="relative z-10 truncate">{{ $panel['competition'] }}</span>
                    @if ($odds && !$decided && $live)
                        <span class="relative z-10 shrink-0 text-[11px] font-medium opacity-75" title="{{ __('Chances of :team to win', ['team' => $panel['home']['name']]) }}">{{ $odds['win'] }}%</span>
                    @endif
                </div>
                <div class="flex flex-1 flex-col gap-1.5 px-3 py-2">
                    @foreach ($sides as $s => $side)
                        @php $mine = $s === 'home'; @endphp
                        <div class="flex items-center gap-2">
                            <div class="min-w-0 flex-1 space-y-1">
                                <p @class(['truncate text-sm font-semibold', 'text-club' => $mine])>{{ $side['name'] }}</p>
                                @if ($infos[$s] && $infos[$s]['total'] > 0)
                                    <x-question-sides :info="$infos[$s]" />
                                @else
                                    <p class="text-[11px] text-ui-muted">{{ ($side['virtual'] ?? false) ? __('goals of the real match') : (($side['bot'] ?? false) ? __('Bots do not answer questions.') : __('no answers')) }}</p>
                                @endif
                            </div>
                            <span data-live-score class="shrink-0 font-display text-3xl font-bold leading-none tabular-nums">{{ $now[$mine ? 0 : 1] }}</span>
                        </div>
                    @endforeach
                    <div class="mt-auto flex items-center justify-between gap-2 pt-1 text-[11px] text-ui-muted">
                        <span>{{ __('players: :n', ['n' => (int) ($panel['home']['numbers']['players']['now'] ?? 0)]) }}</span>
                        @unless ($panel['away']['virtual'] ?? false)
                            <span>{{ __('players: :n', ['n' => (int) ($panel['away']['numbers']['players']['now'] ?? 0)]) }}</span>
                        @endunless
                    </div>
                    <p class="truncate text-[11px] {{ $last ? 'font-semibold text-ui-ink' : 'text-ui-muted' }}">{{ $last ?? ($live ? __('no changes yet') : __('final result')) }}</p>
                    @if ($odds && !$decided && $live)
                        <div class="h-[3px] overflow-hidden rounded-full bg-club/15"><div class="h-full rounded-full bg-club/70 transition-all duration-700" style="width: {{ $odds['win'] }}%"></div></div>
                    @endif
                </div>
                <div x-show="arranging" x-cloak class="flex justify-between border-t border-ui-line px-2 py-1">
                    <button type="button" @click.stop="move(@js($key), -1)" class="px-2 text-ui-muted" aria-label="{{ __('Move left') }}">◀</button>
                    <button type="button" @click.stop="move(@js($key), 1)" class="px-2 text-ui-muted" aria-label="{{ __('Move right') }}">▶</button>
                </div>
            </div>
        @endforeach
    </div>

    {{-- Okno pojedynku: obie strony (typ, bonusy, pytania z odpowiedziami, zawodnicy) i na dole zwijany wykres szans --}}
    {{-- Przeniesione do <body>: <main> ma view-transition-name (osobny kontekst warstw), więc okno chowało się pod nagłówkiem i stopką --}}
    <template x-teleport="body" wire:key="live-board-modal">
    <div x-show="open !== null" x-cloak x-transition.opacity class="fixed inset-0 z-[70] grid place-items-end bg-black/50 p-0 sm:place-items-center sm:p-4" @click.self="open = null">
        <div class="max-h-[92svh] w-full overflow-y-auto rounded-t-2xl bg-ui-surface sm:max-w-3xl sm:rounded-2xl">
            @foreach ($panels as $panel)
                @php
                    $fx = $panel['fixture'];
                    $now = [(int) $fx['home']['now'], (int) $fx['away']['now']];
                    $trophy = $panel['trophy'] ?? null;
                    $shared = array_intersect(array_column($panel['home']['players'], 'id'), array_column($panel['away']['players'], 'id'));
                @endphp
                <div x-show="open === @js((string) $panel['key'])" x-cloak wire:key="detail-{{ $panel['key'] }}">
                    <div @class(['sticky top-0 z-10 flex items-center justify-between gap-2 px-4 py-2.5 text-sm font-semibold', 'comp-banner !rounded-none !border-x-0 !border-t-0 !shadow-none' => $trophy, 'bg-club text-club-ink' => !$trophy])
                        @if ($trophy) style="{{ \App\Support\CompetitionColors::style($trophy) }}" @endif>
                        <span class="relative z-10 truncate">{{ $panel['competition'] }} · {{ $panel['home']['name'] }} {{ $now[0] }}:{{ $now[1] }} {{ $panel['away']['name'] }}</span>
                        <button type="button" @click="open = null" class="relative z-10 shrink-0 rounded-md px-1.5" aria-label="{{ __('Close') }}"><x-ui.icon name="x-mark" variant="micro" /></button>
                    </div>
                    <div class="space-y-3 p-3">
                        @if ($panel['away']['virtual'] ?? false)
                            <p class="rounded-xl bg-ui-raised/60 px-3 py-2 text-sm">{{ __('Lech Poznań: :lech goals of Lech (and own goals of your players :own) − your defence :defence = :goals goals', ['lech' => $lech[0], 'own' => $panel['home']['numbers']['own_goals'] ?? 0, 'defence' => $panel['home']['numbers']['defense']['now'] ?? 0, 'goals' => $now[1]]) }}</p>
                        @else
                            <div class="grid gap-3 sm:grid-cols-2">
                                @include('partials.live-side-card', ['side' => $panel['home'], 'other' => $panel['away'], 'left' => true, 'goals' => $now[0]])
                                @include('partials.live-side-card', ['side' => $panel['away'], 'other' => $panel['home'], 'left' => false, 'goals' => $now[1]])
                            </div>
                        @endif
                        @if ($panel['tiebreak'])
                            <p class="text-xs text-ui-muted">{{ __('A draw is decided by the experience of the fielded players (:home – :away), then by who tipped first.', ['home' => number_format($panel['home']['experience'], 1, ',', ''), 'away' => number_format($panel['away']['experience'], 1, ',', '')]) }}</p>
                        @endif
                        @include('partials.live-chances-chart', ['history' => $panel['history'] ?? [], 'team' => $panel['home']['name'], 'odds' => ($fx['decided'] ?? false) ? null : ($panel['odds'] ?? null)])
                    </div>
                </div>
            @endforeach
        </div>
    </div>
    </template>
</div>
