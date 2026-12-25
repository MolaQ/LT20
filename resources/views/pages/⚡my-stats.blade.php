<?php

use App\Models\Matchday;
use App\Models\Season;
use App\Models\Tip;
use App\Support\Premium;
use App\Support\PremiumStats;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Statystyki premium (przebudowa 2.0, etap I): forma, punkty w kolejkach, serie i odznaki, „co jeśli” z rywalem
 * i mapa typów (cała gra albo moja liga). Bez premium: podgląd zachęty z linkiem do wsparcia. Liczy App\Support\PremiumStats.
 */
new #[Layout('layouts::shell')] class extends Component {
    /** Mapa typów: 'all' (wszyscy gracze) albo 'league' (moja liga). */
    public string $mapScope = 'all';

    public function render(): View
    {
        return $this->view()->title(__('My stats'));
    }

    #[Computed]
    public function premium(): bool
    {
        return Premium::isActive(auth()->user());
    }

    #[Computed]
    public function season(): ?Season
    {
        return Season::current();
    }

    #[Computed]
    public function rows(): array
    {
        return $this->premium && $this->season ? PremiumStats::rows(auth()->user(), $this->season) : [];
    }

    #[Computed]
    public function focus(): ?Matchday
    {
        return $this->premium && $this->season ? PremiumStats::focusMatchday($this->season) : null;
    }

    /** Mój typ w kolejce „co jeśli” jako [Lech, rywal]. */
    #[Computed]
    public function myTip(): ?array
    {
        $tip = $this->focus ? Tip::where('matchday_id', $this->focus->id)->where('user_id', auth()->id())->first() : null;

        return $tip ? [(int) $tip->lech_goals, (int) $tip->opponent_goals] : null;
    }

    #[Computed]
    public function rival(): ?array
    {
        return $this->focus ? PremiumStats::rival(auth()->user(), $this->focus) : null;
    }

    /**
     * Porównanie z rywalem w lidze (premium, 09.12.2026): rywal z najbliższej kolejki (gracz, nie bot) i jego kolejki.
     *
     * @return array{name: string, user_id: int, rows: list<array<string, mixed>>}|null
     */
    #[Computed]
    public function rivalCompare(): ?array
    {
        if (!$this->premium || !$this->season || !$this->focus) {
            return null;
        }
        $team = \App\Support\LeagueRival::team(auth()->user(), $this->focus);
        $user = $team?->user;

        return $user instanceof \App\Models\User ? ['name' => (string) $team->name, 'user_id' => (int) $user->id, 'rows' => PremiumStats::rows($user, $this->season)] : null;
    }

    /** Historia zakończonych sezonów gracza (App\Support\TeamHistory) od najstarszego, premium. */
    #[Computed]
    public function seasonsHistory(): array
    {
        if (!$this->premium) {
            return [];
        }
        $awards = \App\Models\HallOfFameAward::where('user_id', auth()->id())->get();

        return array_reverse(\App\Support\TeamHistory::for(auth()->id(), null, $awards));
    }

    /**
     * Bieżący, jeszcze niezakończony sezon jako pierwsza kolumna „Twoich sezonów” (16.12.2026): stan w każdych rozgrywkach
     * (PlayerStats::competitions), żeby karta nie była pusta przed końcem pierwszego sezonu.
     *
     * @return list<array{name: string, key: string, result: string}>
     */
    #[Computed]
    public function seasonNow(): array
    {
        $user = auth()->user();
        if (!$this->premium || !$this->season || !$user instanceof \App\Models\User || $this->season->status === \App\Enums\SeasonStatus::Finished) {
            return [];
        }

        return array_map(fn(array $row) => ['name' => $row['name'], 'key' => $row['trophy'], 'result' => $row['status'] !== '' ? $row['status'] : $row['won'] . '–' . $row['drawn'] . '–' . $row['lost']],
            array_values(\App\Support\PlayerStats::competitions($user, $this->season)));
    }

    /** Twój sezon w liczbach: dla każdego gracza z listy sezonu, także bez premium. */
    #[Computed]
    public function wrap(): ?array
    {
        return $this->season && auth()->user() ? PremiumStats::wrap(auth()->user(), $this->season) : null;
    }

    /** Podsumowanie ostatniego zakończonego sezonu (2.4.122), przez pierwsze kolejki nowego sezonu albo w przerwie. */
    #[Computed]
    public function summarySeason(): ?Season
    {
        return PremiumStats::summarySeason($this->season);
    }

    #[Computed]
    public function summaryWrap(): ?array
    {
        return $this->summarySeason && auth()->user() ? PremiumStats::wrap(auth()->user(), $this->summarySeason) : null;
    }

    /** Mapa typów dopiero po pierwszym gwizdku (wcześniej zdradzałaby typy). */
    #[Computed]
    public function tipMap(): ?array
    {
        if (!$this->focus || $this->focus->isOpenForTips()) {
            return null;
        }

        return PremiumStats::tipMap(PremiumStats::tips($this->focus, $this->mapScope === 'league' ? auth()->user() : null));
    }
}; ?>

<div class="flex flex-col gap-3.5">
    @php
        $bannerRows = $this->rows;
        $bannerStreaks = $bannerRows !== [] ? \App\Support\PremiumStats::streaks($bannerRows) : null;
    @endphp
    <x-page-banner :eyebrow="'★ '.__('Premium')" :title="__('My stats')"
        :subtitle="$this->season ? $this->season->title : null">
        @if ($bannerStreaks)
            <x-slot:aside>
                <div class="grid grid-cols-3 gap-2 text-center">
                    @foreach ([
                        [array_sum(array_column($bannerRows, 'points')) + array_sum(array_column($bannerRows, 'bonus')), __('points')],
                        [\App\Support\PremiumStats::form($bannerRows).'%', __('form (last 5)')],
                        [$bannerStreaks['best'], __('best streak')],
                    ] as [$value, $label])
                        <div class="min-w-20 rounded-xl bg-white/10 px-3 py-2 ring-1 ring-white/10">
                            <b class="block font-display text-2xl tabular-nums leading-none">{{ $value }}</b>
                            <span class="text-[11px] font-semibold uppercase tracking-wider text-white/60">{{ $label }}</span>
                        </div>
                    @endforeach
                </div>
            </x-slot:aside>
        @endif
    </x-page-banner>

    {{--
        Twój sezon w liczbach (09.12.2026): dla każdego gracza, z przyciskiem udostępnienia grafiki. Kafelki: punkty,
        najlepsza kolejka, celność, dokładne wyniki, ulubiony typ, miejsce w lidze i najwyższe zwycięstwo.
    --}}
    @if (($wrap = $this->wrap) && $wrap['played'] > 0)
        @include('partials.season-wrap', ['wrap' => $wrap, 'team' => auth()->user(), 'season' => $this->season, 'seasonTitle' => $this->season?->title, 'title' => __('Your season in numbers')])
    @endif

    {{-- Podsumowanie zakończonego sezonu (2.4.122): miejsce, najlepsza kolejka, trofea; gotowe do udostępnienia --}}
    @if (($summary = $this->summaryWrap) && $summary['played'] > 0)
        @include('partials.season-wrap', ['wrap' => $summary, 'team' => auth()->user(), 'season' => $this->summarySeason, 'seasonTitle' => $this->summarySeason?->title, 'title' => __('Your season summary'),
            'post' => __('My :season in LechTYPER: :points pts', ['season' => $this->summarySeason?->title, 'points' => $summary['points']])])
    @endif

    @if (!$this->premium)
        {{-- Bez premium: rozmyty podgląd i zachęta. --}}
        <x-ui.card hero class="text-center">
            <p class="font-display text-2xl font-semibold uppercase">{{ __('The joy of numbers') }}</p>
            <p class="mt-1 text-sm opacity-90">{{ __('Form, streaks, badges, what-if with your rival and the map of everyone\'s tips. All in Premium.') }}</p>
            <div class="pointer-events-none my-4 grid select-none grid-cols-3 gap-2 blur-[3px]" aria-hidden="true">
                <x-ui.ring :value="67" color="gold" :label="__('form')" />
                <x-ui.ring :value="44" :label="__('outcomes')" />
                <x-ui.ring :value="12" color="good" :label="__('exact')" />
            </div>
            <x-ui.button variant="light" :href="route('support')">{{ __('Get Premium') }}</x-ui.button>
        </x-ui.card>
    @elseif (!$this->season)
        <x-ui.card>{{ __('No season yet.') }}</x-ui.card>
    @else
        @php
            $rows = $this->rows;
            $streaks = \App\Support\PremiumStats::streaks($rows);
            $played = max(1, $streaks['played']);
        @endphp

        @php
            $tipSum = array_sum(array_column($rows, 'points'));
            $bonusSum = array_sum(array_column($rows, 'bonus'));
            $recent = array_slice($rows, -8);
        @endphp

        {{--
            Forma (09.12.2026, przebudowa): duży pierścień formy obok kafelków ostatnich kolejek (kolor = wynik typu)
            i czterech liczników z paskami, zamiast trzech pustych pierścieni i osobnych kafelków.
        --}}
        @php $cmp = $rows !== [] ? $this->rivalCompare : null; @endphp
        {{-- Na komputerach forma i porównanie z rywalem obok siebie (16.12.2026), na telefonie jedno pod drugim --}}
        <div @class(['grid items-start gap-3.5', 'lg:grid-cols-2' => $cmp])>
        {{-- Kompaktowo (16.12.2026): forma i punkty w kolejkach w lewej kolumnie, rywal w prawej, bez pustych miejsc --}}
        <div class="flex min-w-0 flex-col gap-3.5">
        <x-stats.card icon="arrow-trending-up" :title="__('Your form')">
            <div class="grid items-center gap-5 sm:grid-cols-[auto_minmax(0,1fr)]">
            <x-ui.ring :value="\App\Support\PremiumStats::form($rows)" color="gold" :label="__('form (last 5)')" class="[&>div:first-child]:size-28" />
            <div class="space-y-4">
                <div>
                    <div class="mb-1.5 text-[11px] font-bold uppercase tracking-wider text-ui-muted">{{ __('Last matchdays') }}</div>
                    @if ($recent === [])
                        <p class="text-sm text-ui-muted">{{ __('Charts appear after the first settled matchday.') }}</p>
                    @else
                        <div class="flex flex-wrap gap-1.5">
                            @foreach ($recent as $row)
                                @php
                                    [$tileClass, $tileTitle] = match (true) {
                                        !$row['has_tip'] => ['border border-dashed border-ui-line text-ui-muted', __('No tip')],
                                        $row['exact'] => ['bg-gold text-black', __('Exact score')],
                                        $row['outcome'] => ['bg-good-soft text-good ring-1 ring-good/30', __('Correct outcome')],
                                        default => ['bg-bad-soft text-bad ring-1 ring-bad/30', __('Missed')],
                                    };
                                @endphp
                                <div class="{{ $tileClass }} flex w-12 flex-col items-center rounded-xl py-1.5" title="{{ $tileTitle }}" wire:key="form-{{ $row['number'] }}">
                                    <span class="text-[11px] font-semibold uppercase opacity-80">{{ __('MD :number', ['number' => $row['number']]) }}</span>
                                    <span class="ui-num text-lg font-extrabold leading-tight">{{ $row['has_tip'] ? $row['points'] : '–' }}</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
                <div @class(['grid grid-cols-2 gap-x-5 gap-y-3', 'lg:grid-cols-4' => !$cmp])>
                    @foreach ([
                        [__('correct outcomes'), $streaks['outcome'], $streaks['played'], 'bg-club'],
                        [__('exact scores'), $streaks['exact'], $streaks['played'], 'bg-gold'],
                        [__('current streak'), $streaks['current'], max($streaks['best'], 1), 'bg-good'],
                        [__('best streak'), $streaks['best'], max($streaks['played'], 1), 'bg-good'],
                    ] as [$label, $value, $of, $bar])
                        <div>
                            <div class="flex items-baseline justify-between gap-2">
                                <span class="truncate text-xs text-ui-muted">{{ $label }}</span>
                                <span class="ui-num shrink-0 text-sm font-extrabold">{{ $value }}@if ($loop->index < 2)<span class="font-semibold text-ui-muted">/{{ $of }}</span>@endif</span>
                            </div>
                            <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-ui-raised">
                                <div class="{{ $bar }} h-full rounded-full" style="width: {{ $of > 0 ? round(min(1, $value / $of) * 100) : 0 }}%"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
            </div>
        </x-stats.card>

        {{-- Punkty w kolejkach: podsumowanie nad wykresem, słupki o stałej szerokości (nie rozciągają się na pół ekranu) --}}
        <x-stats.card icon="chart-bar" :title="__('Points per matchday')">
            @if ($rows === [])
                <p class="text-sm text-ui-muted">{{ __('Charts appear after the first settled matchday.') }}</p>
            @else
                @php $peak = max(1, ...array_map(fn ($r) => $r['points'] + $r['bonus'], $rows)); @endphp
                <div class="grid grid-cols-3 gap-2 text-center">
                    @foreach ([
                        [$tipSum, __('tip points'), 'bg-club'],
                        [$bonusSum, __('bonus points'), 'bg-gold'],
                        [number_format(($tipSum + $bonusSum) / max(1, count($rows)), 1, ',', ''), __('average per matchday'), null],
                    ] as [$value, $label, $dot])
                        <div class="rounded-xl bg-ui-raised px-2 py-2.5 ring-1 ring-ui-line/60">
                            <b class="ui-num block text-xl leading-none">{{ $value }}</b>
                            <span class="mt-1 flex items-center justify-center gap-1 text-[11px] text-ui-muted">
                                @if ($dot)<span class="{{ $dot }} inline-block size-2 rounded-full"></span>@endif
                                {{ $label }}
                            </span>
                        </div>
                    @endforeach
                </div>
                @php $bestRow = collect($rows)->sortByDesc(fn ($r) => $r['points'] + $r['bonus'])->first(); @endphp
                <div class="relative h-36 rounded-xl px-2 pt-5 sm:h-40"
                    style="background-image: repeating-linear-gradient(to top, var(--ui-line) 0 1px, transparent 1px 25%); background-position: 0 1.25rem;"
                    x-data="{ on: false }" x-intersect.once="on = true">
                    <div class="flex h-full items-end justify-center gap-2 sm:gap-3">
                        @foreach ($rows as $i => $row)
                            @php $isBest = $bestRow && $bestRow['number'] === $row['number'] && $row['points'] + $row['bonus'] > 0; @endphp
                            <div class="flex h-full w-full max-w-12 flex-col items-center justify-end gap-1" wire:key="bar-{{ $row['number'] }}"
                                title="{{ __('MD :number', ['number' => $row['number']]) }}: {{ $row['points'] }} + {{ $row['bonus'] }}">
                                <span @class(['ui-num text-xs font-bold sm:text-sm', 'text-gold' => $isBest])>@if ($isBest)★ @endif{{ $row['points'] + $row['bonus'] }}</span>
                                <div class="flex w-full flex-col justify-end overflow-hidden rounded-t-md shadow-sm transition-[height] duration-700 ease-out"
                                    :style="on ? 'height: {{ round(($row['points'] + $row['bonus']) / $peak * 100) }}%' : 'height: 0%'"
                                    style="transition-delay: {{ $i * 60 }}ms">
                                    <div class="bg-gold" style="flex: {{ $row['bonus'] }} 0 0"></div>
                                    <div class="bg-club" style="flex: {{ $row['points'] }} 0 0"></div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="-mt-2 flex justify-center gap-2 px-2 sm:gap-3">
                    @foreach ($rows as $row)
                        <span class="w-full max-w-12 text-center text-[11px] text-ui-muted">{{ $row['number'] }}</span>
                    @endforeach
                </div>
                <div class="flex flex-wrap items-center justify-center gap-x-4 gap-y-1 text-xs text-ui-muted">
                    <span class="inline-flex items-center gap-1.5"><span class="inline-block size-2.5 rounded-sm bg-club"></span>{{ __('tip points') }}</span>
                    <span class="inline-flex items-center gap-1.5"><span class="inline-block size-2.5 rounded-sm bg-gold"></span>{{ __('bonus points') }}</span>
                </div>
            @endif
        </x-stats.card>
        </div>

        {{--
            Ty kontra rywal (09.12.2026): rywal w lidze z najbliższej kolejki. Cztery wskaźniki z paskami obok siebie
            i punkty w kolejkach parami słupków (Ty w barwie klubu, rywal szary).
        --}}
        @if ($cmp)
            @php
                $theirs = $cmp['rows'];
                $theirStreaks = \App\Support\PremiumStats::streaks($theirs);
                $theirPlayed = max(1, $theirStreaks['played']);
                $sum = fn (array $list) => array_sum(array_column($list, 'points')) + array_sum(array_column($list, 'bonus'));
                $metrics = [
                    [__('points'), $sum($rows), $sum($theirs), false],
                    [__('form (last 5)'), \App\Support\PremiumStats::form($rows), \App\Support\PremiumStats::form($theirs), true],
                    [__('correct outcomes'), (int) round($streaks['outcome'] / $played * 100), (int) round($theirStreaks['outcome'] / $theirPlayed * 100), true],
                    [__('exact scores'), $streaks['exact'], $theirStreaks['exact'], false],
                ];
                $byNumber = collect($theirs)->keyBy('number');
                $pairPeak = max(1, ...array_map(fn ($r) => $r['points'] + $r['bonus'], array_merge($rows, $theirs)));
            @endphp
            <x-stats.card icon="scale" :title="__('You vs your rival')">
                <div class="flex items-center justify-between gap-3 text-sm font-semibold">
                    <span class="flex min-w-0 items-center gap-2"><x-crest :team="auth()->user()" :size="22" /><span class="truncate text-club">{{ __('You') }}</span></span>
                    <span class="text-xs font-bold uppercase tracking-wider text-ui-muted">vs</span>
                    <span class="flex min-w-0 items-center justify-end gap-2"><span class="truncate">{{ $cmp['name'] }}</span><x-crest :user-id="$cmp['user_id']" :size="22" /></span>
                </div>
                <div class="space-y-3">
                    @foreach ($metrics as [$label, $me, $them, $percent])
                        @php $top = max(1, $me, $them); @endphp
                        <div>
                            <div class="mb-1 flex items-baseline justify-between text-sm">
                                <b class="ui-num {{ $me >= $them ? 'text-club' : '' }}">{{ $me }}{{ $percent ? '%' : '' }}</b>
                                <span class="text-xs text-ui-muted">{{ $label }}</span>
                                <b class="ui-num {{ $them > $me ? 'text-ui-ink' : 'text-ui-muted' }}">{{ $them }}{{ $percent ? '%' : '' }}</b>
                            </div>
                            <div class="grid grid-cols-2 gap-1">
                                <div class="flex h-2 justify-end overflow-hidden rounded-s-full bg-ui-raised"><div class="h-full rounded-s-full bg-club" style="width: {{ round($me / $top * 100) }}%"></div></div>
                                <div class="flex h-2 overflow-hidden rounded-e-full bg-ui-raised"><div class="h-full rounded-e-full bg-zinc-400 dark:bg-zinc-500" style="width: {{ round($them / $top * 100) }}%"></div></div>
                            </div>
                        </div>
                    @endforeach
                </div>
                <div class="mt-auto flex h-28 items-end justify-center gap-2 sm:gap-3">
                    @foreach ($rows as $row)
                        @php $their = $byNumber->get($row['number']); @endphp
                        <div class="flex h-full w-full max-w-14 flex-col items-center justify-end gap-1" wire:key="cmp-{{ $row['number'] }}">
                            <div class="flex h-full w-full items-end justify-center gap-0.5">
                                <div class="w-1/2 rounded-t bg-club" style="height: {{ round(($row['points'] + $row['bonus']) / $pairPeak * 100) }}%" title="{{ __('You') }}: {{ $row['points'] + $row['bonus'] }}"></div>
                                <div class="w-1/2 rounded-t bg-zinc-400 dark:bg-zinc-500" style="height: {{ $their ? round(($their['points'] + $their['bonus']) / $pairPeak * 100) : 0 }}%" title="{{ $cmp['name'] }}: {{ $their ? $their['points'] + $their['bonus'] : '–' }}"></div>
                            </div>
                            <span class="text-[11px] text-ui-muted">{{ $row['number'] }}</span>
                        </div>
                    @endforeach
                </div>
            </x-stats.card>
        @endif
        </div>




        {{-- Co jeśli: punkty za typ dla każdego wyniku, z rywalem po pierwszym gwizdku --}}
        @if ($this->focus)
            @php
                $rival = $this->rival;
                $grid = \App\Support\PremiumStats::whatIf($this->myTip, $rival['tip'] ?? null);
                $real = $this->focus->lech_goals !== null ? [$this->focus->lech_goals, $this->focus->opponent_goals] : null;
                // Siatka w kolejności gospodarz (wiersze) i gość (kolumny); komórki i typy dalej z perspektywy Lecha.
                $focusHome = (bool) $this->focus->is_home;
                $hostName = (string) ($focusHome ? config('club.short_name') : $this->focus->opponent);
                $guestName = (string) ($focusHome ? $this->focus->opponent : config('club.short_name'));
                $range = range(0, \App\Support\PremiumStats::GRID);
            @endphp
            {{-- Na komputerach „co jeśli” i mapa typów obok siebie (16.12.2026), żeby siatka nie pływała w pustej karcie --}}
            <div class="grid items-start gap-3.5 lg:grid-cols-2">
            <x-stats.card icon="calculator" :title="__('What if? Matchday :number', ['number' => $this->focus->number])"
                :hint="__('How many points your tip gets for every possible score of the match. Rows: goals of :home (host), columns: goals of :away (guest).', ['home' => $hostName, 'away' => $guestName])">
                @if (!$this->myTip)
                    <x-ui.button :href="route('tips')">{{ __('Make a tip') }}</x-ui.button>
                @else
                    <div class="flex flex-wrap items-center gap-2 text-sm">
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-club/10 px-3 py-1 font-semibold text-club ring-1 ring-club/30">{{ __('Your tip :score', ['score' => $this->focus->orderScore($this->myTip[0], $this->myTip[1])]) }}</span>
                        @if ($rival)
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-ui-raised px-3 py-1 font-semibold">{{ $rival['name'] }}: {{ $rival['tip'] ? $this->focus->orderScore($rival['tip'][0], $rival['tip'][1]) : __('hidden until kick-off') }}</span>
                        @endif
                    </div>
                    <div class="overflow-x-auto" data-no-swipe>
                        <table class="mx-auto border-separate border-spacing-1 text-center text-sm">
                            <thead>
                                <tr>
                                    <th class="px-1 text-[11px] font-bold uppercase text-ui-muted">{{ mb_strtoupper($hostName) }} ↓ · {{ mb_strtoupper($guestName) }} →</th>
                                    @foreach ($range as $guestGoals)
                                        <th class="w-12 text-xs font-bold text-ui-muted sm:w-14 lg:w-12 xl:w-14">{{ $guestGoals }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($range as $hostGoals)
                                    <tr>
                                        <th class="pe-2 text-right text-xs font-bold text-ui-muted">{{ $hostGoals }}</th>
                                        @foreach ($range as $guestGoals)
                                            @php
                                                [$lech, $opponent] = \App\Support\ScoreLine::pair($focusHome, $hostGoals, $guestGoals);
                                                $cell = $grid[$lech][$opponent];
                                                $isReal = $real && $real[0] === $lech && $real[1] === $opponent;
                                                $isMine = $this->myTip[0] === $lech && $this->myTip[1] === $opponent;
                                                $tone = $cell['rival'] === null ? null : ($cell['me'] <=> $cell['rival']);
                                            @endphp
                                            <td @class([
                                                'size-12 rounded-lg font-bold ui-num sm:size-14 lg:size-12 xl:size-14',
                                                'bg-good-soft text-good' => $tone === 1,
                                                'bg-bad-soft text-bad' => $tone === -1,
                                                'bg-club text-club-ink' => $tone === null && $isMine,
                                                'bg-club/15 text-club' => $tone === null && !$isMine && $cell['me'] > 0,
                                                'bg-ui-raised text-ui-muted' => ($tone === 0) || ($tone === null && !$isMine && !$cell['me']),
                                                'ring-2 ring-gold' => $isReal,
                                                'ring-2 ring-club' => $isMine && $tone !== null,
                                            ]) title="{{ $hostGoals }}:{{ $guestGoals }}">
                                                <span class="text-base">{{ $cell['me'] }}</span>@if ($cell['rival'] !== null)<span class="text-[11px] font-semibold opacity-70">/{{ $cell['rival'] }}</span>@endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="text-xs text-ui-muted">
                        @if ($rival && $rival['tip'])
                            {{ __('Your points / your rival\'s points. Green: you win the tip duel, red: your rival does.') }}
                        @else
                            {{ __('The darkest cell is your tip. After kick-off you will also see your rival\'s points and who wins the duel for each score.') }}
                        @endif
                    </p>
                @endif
            </x-stats.card>

            {{-- Mapa typów --}}
            <x-stats.card icon="table-cells" :title="__('Tip map')">
                @if (!$this->tipMap)
                    <p class="text-sm text-ui-muted">{{ __('The map shows everyone\'s tips after kick-off.') }}</p>
                @else
                    <x-ui.segmented wire:model.live="mapScope" :options="['all' => __('Everyone'), 'league' => __('My league')]" />
                    @php $map = $this->tipMap; @endphp
                    {{-- Wiersze: gole gospodarza, kolumny: gole gościa (jak w siatce „co jeśli”) --}}
                    <div class="grid gap-1" style="grid-template-columns: auto repeat({{ \App\Support\PremiumStats::GRID + 1 }}, minmax(0, 1fr))">
                        <span class="text-[11px] font-bold uppercase leading-tight text-ui-muted">{{ $hostName }} ↓<br>{{ $guestName }} →</span>
                        @foreach ($range as $guestGoals)
                            <span class="text-center text-xs text-ui-muted">{{ $guestGoals }}{{ $guestGoals === \App\Support\PremiumStats::GRID ? '+' : '' }}</span>
                        @endforeach
                        @foreach ($range as $hostGoals)
                            <span class="pe-1 text-end text-xs text-ui-muted">{{ $hostGoals }}{{ $hostGoals === \App\Support\PremiumStats::GRID ? '+' : '' }}</span>
                            @foreach ($range as $guestGoals)
                                @php
                                    [$lech, $opponent] = \App\Support\ScoreLine::pair($focusHome, $hostGoals, $guestGoals);
                                    $count = $map['grid'][$lech][$opponent];
                                    $share = $count / $map['max'];
                                @endphp
                                <span class="grid aspect-square place-items-center rounded-lg text-xs font-bold ui-num"
                                    style="background: color-mix(in oklab, var(--club-primary) {{ round($share * 85) }}%, var(--ui-raised)); color: {{ $share > .5 ? 'white' : 'inherit' }}">
                                    {{ $count ?: '' }}
                                </span>
                            @endforeach
                        @endforeach
                    </div>
                    <p class="text-xs text-ui-muted">{{ trans_choice(':count tip|:count tips', $map['count'], ['count' => $map['count']]) }}</p>
                @endif
            </x-stats.card>
            </div>
        @endif

        {{--
            Historia sezonów (premium, 09.12.2026): kolumna na zakończony sezon, od najstarszego, z wynikami we wszystkich
            rozgrywkach w ich barwach (zwycięstwo z pucharem) i punktami Hall of Fame. Przewijanie jak w ścieżkach meczów.
        --}}
        <x-stats.card icon="calendar-days" :title="__('Your seasons')">
            @if ($this->seasonsHistory === [] && $this->seasonNow === [])
                <p class="text-sm text-ui-muted">{{ __('Your history appears here after your first finished season.') }}</p>
            @else
                <x-ui.scroller class="relative">
                    <ol class="flex gap-2.5">
                        {{-- Bieżący sezon (16.12.2026): stan na teraz, w ramce w barwie klubu --}}
                        @if ($this->seasonNow !== [])
                            <li class="flex min-w-60 max-w-sm grow shrink-0 basis-60 flex-col gap-1.5 rounded-xl border border-club/40 bg-club/[0.04] p-2" wire:key="hist-now">
                                <div class="flex items-baseline justify-between gap-2 px-1">
                                    <span class="truncate font-display text-sm font-bold">{{ $this->season->title }}</span>
                                    <span class="inline-flex shrink-0 items-center gap-1 text-[11px] font-semibold text-club"><span class="size-1.5 animate-pulse rounded-full bg-club"></span>{{ __('in progress') }}</span>
                                </div>
                                @foreach ($this->seasonNow as $row)
                                    @php $c = \App\Support\CompetitionColors::for($row['key']); @endphp
                                    <div class="flex items-center justify-between gap-2 rounded-lg px-2 py-1.5 text-xs"
                                        style="background: linear-gradient(120deg, {{ $c['bg1'] }}, {{ $c['bg2'] }}); color: {{ $c['ink'] }};">
                                        <span class="min-w-0 truncate opacity-90">{{ $row['name'] }}</span>
                                        <span class="shrink-0 font-bold">{{ $row['result'] }}</span>
                                    </div>
                                @endforeach
                            </li>
                        @endif
                        @foreach ($this->seasonsHistory as $past)
                            <li class="flex min-w-60 max-w-sm grow shrink-0 basis-60 flex-col gap-1.5 rounded-xl border border-ui-line p-2" wire:key="hist-{{ $past['season']->id }}">
                                <div class="flex items-baseline justify-between gap-2 px-1">
                                    <span class="truncate font-display text-sm font-bold">{{ $past['season']->title }}</span>
                                    @if ($past['points'] > 0)
                                        <span class="shrink-0 text-[11px] font-semibold text-gold">{{ $past['points'] }} {{ __('HoF pts') }}</span>
                                    @endif
                                </div>
                                @foreach ($past['rows'] as $row)
                                    @php $c = \App\Support\CompetitionColors::for($row['key']); @endphp
                                    <div class="flex items-center justify-between gap-2 rounded-lg px-2 py-1.5 text-xs"
                                        style="background: linear-gradient(120deg, {{ $c['bg1'] }}, {{ $c['bg2'] }}); color: {{ $c['ink'] }};">
                                        <span class="min-w-0 truncate opacity-90">{{ $row['name'] }}</span>
                                        <span class="flex shrink-0 items-center gap-1 font-bold">
                                            @if ($row['winner'])<x-ui.icon name="trophy" variant="micro" style="color: {{ $c['accent'] }}" />@endif
                                            {{ $row['result'] }}
                                        </span>
                                    </div>
                                @endforeach
                            </li>
                        @endforeach
                    </ol>
                </x-ui.scroller>
            @endif
        </x-stats.card>

        {{-- Odznaki są na profilu drużyny (zakładka „Odznaki”), tu tylko skrót, żeby nie dublować --}}
        <a href="{{ route('team.show', ['user' => auth()->id(), 'widok' => 'odznaki']) }}" wire:navigate
            class="group flex items-center gap-3 rounded-2xl border border-ui-line bg-ui-surface px-4 py-3 transition hover:border-club/40">
            <span class="grid size-10 place-items-center rounded-xl bg-gold-soft text-gold"><x-ui.icon name="check-badge" class="size-6" /></span>
            <span class="min-w-0 flex-1">
                <span class="block font-semibold">{{ __('Your badges') }}</span>
                <span class="block text-xs text-ui-muted">{{ __('All badges and your progress are on your team page.') }}</span>
            </span>
            <x-ui.icon name="arrow-right" variant="mini" class="size-5 text-ui-muted transition group-hover:translate-x-1 group-hover:text-club" />
        </a>
    @endif
</div>
