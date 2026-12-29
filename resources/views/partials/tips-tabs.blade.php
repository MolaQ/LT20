{{-- Zakładki strony „Moje typy” poza typowaniem: rozgrywki, statystyki, historia (App\Support\PlayerStats). --}}
@php
    $isPremium = \App\Support\Premium::isActive(auth()->user());
@endphp

@if ($tab === 'competitions')
    @include('partials.competition-matches', ['competitions' => $this->myCompetitions, 'teamName' => auth()->user()->team_name ?: auth()->user()->name, 'teamUser' => auth()->user()])
@elseif ($tab === 'stats')
    @php
        $data = $this->myStats;
        $stats = $data['mine'];
        $extras = $this->myExtras;
        $trophyIcons = \App\Support\HallOfFame::iconUrls();
        $formClasses = ['W' => 'bg-green-100 text-green-800 dark:bg-green-500/20 dark:text-green-200', 'D' => 'bg-zinc-300 text-zinc-800 dark:bg-zinc-600 dark:text-zinc-100', 'L' => 'bg-red-600 text-white'];
        $formLetters = ['W' => 'W', 'D' => 'R', 'L' => 'P'];
    @endphp

    {{-- Miejsce wśród graczy (premium) i forma --}}
    <x-lech-panel :title="__('Place among the players')" :subtitle="__('By points for tips in this season.')" icon="chart-bar">
        <x-slot:actions><x-premium-badge /></x-slot:actions>
        <div class="flex flex-wrap items-center justify-between gap-4">
            @if (!$data['rank'])
                <x-ui.text>{{ __('Available after the first settled matchday.') }}</x-ui.text>
            @elseif ($isPremium)
                <div class="flex items-baseline gap-2">
                    <span class="font-display text-3xl font-bold tabular-nums text-club">{{ $data['rank']['place'] }}.</span>
                    <span class="text-sm text-ui-muted">{{ __('of :count', ['count' => $data['rank']['count']]) }}</span>
                </div>
            @else
                <x-ui.text size="sm">
                    {{ __('Your exact place among the players is a premium feature.') }}
                    <a href="{{ route('support') }}" wire:navigate class="font-semibold text-club underline-offset-2 hover:underline">{{ __('Premium') }}</a>
                </x-ui.text>
            @endif

            @if (count($stats['form']) > 0)
                <div class="flex items-center gap-1">
                    <span class="me-2 text-[11px] font-semibold uppercase tracking-wide text-ui-muted">{{ __('Form') }}</span>
                    @foreach ($stats['form'] as $result)
                        <span class="{{ $formClasses[$result] }} flex size-6 items-center justify-center rounded text-xs font-black">{{ $formLetters[$result] }}</span>
                    @endforeach
                </div>
            @endif
        </div>
    </x-lech-panel>

    @include('partials.player-stats-tiles', ['data' => $data, 'user' => auth()->user()])

    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <x-lech-panel :title="__('Favourite tips (all seasons)')" icon="heart">
            {{-- Siatka: wyniki i opisy w równych kolumnach niezależnie od długości opisu --}}
            <div class="grid grid-cols-[minmax(0,1fr)_auto_auto] items-center gap-x-2 gap-y-3 text-sm">
                @foreach (['mine' => __('Yours'), 'all' => __('All players')] as $key => $label)
                    @php
                        $fav = $extras['favourites'][$key];
                    @endphp
                    <span class="font-medium">{{ $label }}</span>
                    @if ($fav)
                        <span class="justify-self-center rounded-md bg-club text-club-ink px-2 py-0.5 font-black tabular-nums">{{ $fav['score'] }}</span>
                        <span class="whitespace-nowrap text-right text-xs text-ui-muted tabular-nums">{{ __(':count of :total tips', ['count' => $fav['count'], 'total' => $fav['total']]) }}</span>
                    @else
                        <span class="col-span-2 justify-self-end text-ui-muted">—</span>
                    @endif
                @endforeach
            </div>
        </x-lech-panel>

        <x-lech-panel :title="__('Best season')" icon="star">
            @if ($extras['best_season'])
                <p class="font-display text-2xl font-bold text-club">{{ $extras['best_season']['season']?->title }}</p>
                <x-ui.text size="sm">{{ __(':points pts for tips', ['points' => $extras['best_season']['points']]) }}</x-ui.text>
            @else
                <x-ui.text>{{ __('Available after the first settled matchday.') }}</x-ui.text>
            @endif
        </x-lech-panel>

        {{-- Premium: najczęstszy typ w rozgrywkach --}}
        <x-lech-panel :title="__('Favourite tip in each competition')" icon="sparkles">
            <x-slot:actions><x-premium-badge /></x-slot:actions>
            @if (!$isPremium)
                <x-ui.text size="sm">
                    {{ __('Premium shows the most popular tip in every competition of the season.') }}
                    <a href="{{ route('support') }}" wire:navigate class="font-semibold text-club underline-offset-2 hover:underline">{{ __('See premium') }}</a>
                </x-ui.text>
            @else
                {{-- Siatka: wyniki i opisy w równych kolumnach, opis zawsze w jednej linii --}}
                <div class="grid grid-cols-[auto_minmax(0,1fr)_auto_auto] items-center gap-x-2 gap-y-2 text-sm">
                    @forelse ($extras['competitions'] as $row)
                        <div class="contents" wire:key="cfav-{{ $loop->index }}">
                            @if (isset($trophyIcons[$row['trophy']]))
                                <img loading="lazy" decoding="async" src="{{ $trophyIcons[$row['trophy']] }}" alt="{{ __('Trophy') }}" title="{{ __('Trophy') }}" class="size-5 object-contain">
                            @else
                                <x-ui.icon name="trophy" variant="micro" class="text-amber-500" />
                            @endif
                            <span class="min-w-0 truncate" title="{{ $row['name'] }}">{{ $row['name'] }}</span>
                            <span class="justify-self-center rounded-md bg-club text-club-ink px-1.5 py-0.5 text-xs font-black tabular-nums">{{ $row['score'] }}</span>
                            <span class="whitespace-nowrap text-right text-xs text-ui-muted tabular-nums">{{ __(':count of :total tips', ['count' => $row['count'], 'total' => $row['total']]) }}</span>
                        </div>
                    @empty
                        <x-ui.text class="col-span-4">{{ __('No tips yet.') }}</x-ui.text>
                    @endforelse
                </div>
            @endif
        </x-lech-panel>
    </div>
@elseif ($tab === 'club')
    {{-- Mój klub: zawodnicy Lecha w klubie gracza i ich dorobek (desygnowanie) --}}
    @include('partials.club-players', ['clubPlayers' => $this->myClub, 'clubTitle' => __('My squad')])
@elseif ($tab === 'history')
    @php
        $history = $this->myHistory;
        $records = $history['records'];
        $recordTiles = [
            [__('Matches'), $records['played'], 'calendar-days'],
            [__('Won, drawn, lost'), $records['won'] . '–' . $records['drawn'] . '–' . $records['lost'], 'scale'],
            [__('Goals'), $records['for'] . ':' . $records['against'], 'bolt'],
            [__('Most goals in a match'), $records['record_goals'], 'fire'],
            [__('Longest unbeaten run'), $records['unbeaten_best'], 'shield-check'],
            [__('Longest winning streak'), $records['wins_best'], 'arrow-trending-up'],
        ];
    @endphp

    <x-lech-panel :title="__('Personal records (all seasons)')" icon="trophy">
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
            @foreach ($recordTiles as [$label, $value, $tileIcon])
                <div class="flex flex-col gap-1 rounded-xl border border-ui-line bg-zinc-50/60 p-3 dark:bg-white/5">
                    <x-ui.icon :name="$tileIcon" variant="mini" class="text-lech-600 dark:text-lech-300" />
                    <div class="text-2xl font-black leading-tight tabular-nums">{{ $value }}</div>
                    <div class="text-[11px] font-semibold uppercase leading-snug tracking-wide text-ui-muted">{{ $label }}</div>
                </div>
            @endforeach
        </div>
    </x-lech-panel>

    {{-- Bieżący sezon (16.12.2026): historia tworzy się już w trakcie sezonu, rozgrywki z PlayerStats::competitions (myEntries) --}}
    @if ($this->season && $this->season->status !== \App\Enums\SeasonStatus::Finished && count($this->myEntries) > 0)
        <x-lech-panel :title="__('Current season')" icon="calendar-days" flush>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-zinc-50 text-[11px] font-bold uppercase tracking-wider text-ui-muted dark:bg-white/5">
                        <tr>
                            {{-- Nazwa rozgrywek stoi w miejscu przy przewijaniu w bok (24.12.2026) --}}
                            <th class="pin-cell award-head award-sticky sticky start-0 z-10 px-4 py-2 text-left max-md:max-w-44">{{ __('Competition') }}</th>
                            <th class="hidden px-2 py-2 text-left sm:table-cell">{{ __('Status') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('W–D–L') }}</th>
                            <th class="px-4 py-2 text-right">{{ __('Points') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ui-line">
                        @foreach ($this->myEntries as $entry)
                            <tr wire:key="hist-now-{{ $entry['entry_id'] }}">
                                <td class="pin-cell award-sticky sticky start-0 z-10 px-4 py-2.5 max-md:max-w-44">
                                    <span class="flex items-center gap-2 font-semibold">
                                        <span class="comp-badge {{ \App\Support\CompetitionColors::dashed($entry['trophy']) ? 'comp-dashed' : '' }} size-3 shrink-0 rounded-full" style="{{ \App\Support\CompetitionColors::style($entry['trophy']) }}"></span>
                                        {{ $entry['name'] }}
                                    </span>
                                    <span class="mt-0.5 block ps-5 text-xs text-ui-muted sm:hidden">{{ $entry['status'] }}</span>
                                </td>
                                <td class="hidden px-2 py-2.5 text-ui-muted sm:table-cell">{{ $entry['status'] }}</td>
                                <td class="whitespace-nowrap px-2 py-2.5 text-right tabular-nums">{{ $entry['won'] }}–{{ $entry['drawn'] }}–{{ $entry['lost'] }}</td>
                                <td class="px-4 py-2.5 text-right font-black tabular-nums">{{ $entry['points'] ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-lech-panel>
    @endif

    {{-- Starty w rozgrywkach (tabele końcowe zakończonych sezonów) w barwach rozgrywek --}}
    <x-lech-panel :title="__('History in competitions')" icon="building-library" flush>
        <x-slot:actions>
            <x-ui.btn size="xs" icon="archive-box" :href="route('team.show', auth()->user())" wire:navigate>{{ __('Trophy cabinet') }}</x-ui.btn>
        </x-slot:actions>
        @if (count($history['competitions']) === 0)
            <div class="p-4"><x-ui.text>{{ __('History appears after the first finished season.') }}</x-ui.text></div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[34rem] text-sm">
                    <thead class="bg-zinc-50 text-[11px] font-bold uppercase tracking-wider text-ui-muted dark:bg-white/5">
                        <tr>
                            {{-- Nazwa rozgrywek stoi w miejscu przy przewijaniu w bok (24.12.2026) --}}
                            <th class="pin-cell award-head award-sticky sticky start-0 z-10 px-4 py-2 text-left max-md:max-w-44">{{ __('Competition') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('Seasons') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('Best place') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('Titles') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('Wins') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('Goals') }}</th>
                            <th class="px-4 py-2 text-right">{{ __('Points') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ui-line">
                        @foreach ($history['competitions'] as $row)
                            <tr wire:key="hist-{{ $loop->index }}">
                                <td class="pin-cell award-sticky sticky start-0 z-10 px-4 py-2.5 max-md:max-w-44">
                                    <span class="flex items-center gap-2 font-semibold">
                                        <span class="comp-badge {{ \App\Support\CompetitionColors::dashed($row['key']) ? 'comp-dashed' : '' }} size-3 shrink-0 rounded-full" style="{{ \App\Support\CompetitionColors::style($row['key']) }}"></span>
                                        {{ $row['label'] }}
                                    </span>
                                </td>
                                <td class="px-2 py-2.5 text-right tabular-nums">{{ $row['seasons'] }}</td>
                                <td class="px-2 py-2.5 text-right tabular-nums">{{ $row['best'] }}.</td>
                                <td class="px-2 py-2.5 text-right">
                                    @if ($row['titles'] > 0)
                                        <span class="rounded-full bg-amber-400 px-2 py-0.5 text-xs font-black text-amber-950">{{ $row['titles'] }}</span>
                                    @else
                                        <span class="text-zinc-400">—</span>
                                    @endif
                                </td>
                                <td class="px-2 py-2.5 text-right tabular-nums">{{ $row['won'] }}</td>
                                <td class="px-2 py-2.5 text-right tabular-nums">{{ $row['goals'] }}</td>
                                <td class="px-4 py-2.5 text-right font-black tabular-nums">{{ $row['points'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-lech-panel>
@elseif ($tab === 'scalps')
    {{-- Moje skalpy (premium): gracze, z którymi mam lepszy bilans bezpośredni, od największej przewagi. --}}
    @if (!$isPremium)
        <x-premium-lock :title="__('My scalps')" :text="__('With premium you see the rivals you beat more often than they beat you, all seasons and competitions together.')" />
    @elseif (count($this->myScalps) === 0)
        <x-lech-panel :title="__('My scalps')" icon="fire">
            <x-ui.text>{{ __('No scalps yet. Win more matches than you lose against a player and they will appear here.') }}</x-ui.text>
        </x-lech-panel>
    @else
        @include('partials.rival-list', [
            'rivals' => $this->myScalps,
            'title' => __('My scalps'),
            'subtitle' => __('Players you beat more often than they beat you. The biggest lead is on top.'),
            'icon' => 'fire',
            'tone' => 'scalps',
        ])
    @endif
@elseif ($tab === 'blacklist')
    {{-- Czarna lista (premium): rywale, z którymi mam ujemny bilans bezpośredni, od najgorszego bilansu. --}}
    @if (!$isPremium)
        <x-premium-lock :title="__('Blacklist')" :text="__('With premium you see the rivals you lose to more often than you beat them, all seasons and competitions together.')" />
    @elseif (count($this->myBlacklist) === 0)
        <x-lech-panel :title="__('Blacklist')" icon="no-symbol">
            <x-ui.text>{{ __('Your blacklist is empty. Nobody has a better head-to-head record against you.') }}</x-ui.text>
        </x-lech-panel>
    @else
        @include('partials.rival-list', [
            'rivals' => $this->myBlacklist,
            'title' => __('Blacklist'),
            'subtitle' => __('Players who beat you more often than you beat them. The biggest deficit is on top.'),
            'icon' => 'no-symbol',
            'tone' => 'blacklist',
        ])
    @endif
@endif
