<?php

use App\Enums\MatchdayStatus;
use App\Enums\PlayerPosition;
use App\Models\LechPlayer;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\User;
use App\Support\GameStars;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Gwiazdy gry (15.10.2026, przebudowa 16.10.2026): zawodnicy Lecha w drużynach graczy (bez botów, para drużyna + zawodnik,
 * gotowe sumy w `star_stats`, Support\GameStars) do porównania własnych zawodników z cudzymi.
 * Filtry: sezon (domyślnie wszystkie), pozycja, drużyny (wszystkie, moja, porównanie z wybraną drużyną), wybrani zawodnicy
 * (przyciski, kilku naraz), minimum występów, wyszukiwarka (zawodnik albo drużyna od 2 liter), sortowanie w nagłówku, paginacja `?stars=`.
 * Kolumny: miejsce, numer w kolorze pozycji, zawodnik (biret = wychowanek) i drużyna, występy, G, A, CK i obrona (tylko B i O),
 * atak, dorobek (atak + obrona), doświadczenie, % wygranych meczów drużyny z zawodnikiem. Nad tabelą liderzy sezonu.
 * 30.11.2026: klik w zawodnika otwiera listę drużyn, które go wystawiały (doświadczenie, potem % wygranych, potem dorobek),
 * a obok mniejszej tabeli przyciski filtrów: sezon, pozycja, tylko wychowankowie, występy.
 */
new #[Layout('layouts::public')] class extends Component {
    use WithPagination;

    /** Parametr strony w adresie (?stars=2). */
    private const PAGE = 'stars';

    public const PER_PAGE_OPTIONS = [25, 50, 100];

    /** Kolumny do sortowania: klucz => wyrażenie w zapytaniu. */
    public const SORTS = [
        'number' => 'lp.number', 'name' => 'lp.name', 'fielded' => 's.fielded', 'goals' => 's.goals', 'assists' => 's.assists',
        'clean_sheets' => 's.clean_sheets', 'attack' => 's.attack', 'defense' => 's.defense', 'contribution' => 's.contribution',
        'experience' => 's.experience', 'win_pct' => 's.win_pct',
    ];

    /** 0 = wszystkie sezony. */
    public int $season = 0;

    /** '' = wszystkie pozycje, inaczej PlayerPosition. */
    public string $position = '';

    /** 'all' (wszystkie drużyny), 'mine' (moja drużyna) albo 'compare' (moja i wybrana). */
    public string $clubs = 'all';

    /** Drużyna do porównania (id gracza), 0 = brak. */
    public int $compareId = 0;

    /** Wpisywana nazwa drużyny do porównania. */
    public string $compareSearch = '';

    /** Wybrani zawodnicy (id z lech_players); pusto = wszyscy. @var array<int, int> */
    public array $picked = [];

    public int $minGames = 1;

    /** 1 = tylko wychowankowie Akademii. */
    public int $academy = 0;

    /** Zawodnik, którego drużyny pokazuje arkusz „Kto ma zawodnika” (0 = zamknięty). */
    public int $ownersOf = 0;

    public string $search = '';

    /** Domyślnie: doświadczenie, potem % wygranych, potem dorobek (prośba z 30.11.2026). */
    public string $sort = 'experience';

    public string $dir = 'desc';

    public int $perPage = 25;

    public function render(): View
    {
        // Opis dla wyszukiwarek i podglądu linku (App\Support\Seo).
        \App\Support\Seo::description(__('Compare your Lech players with those of other clubs: every club has its own numbers, counted from the matchdays in which it fielded the player.'));

        return $this->view()->title(__('Game stars'));
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['season', 'position', 'clubs', 'minGames', 'search', 'perPage', 'academy'], true)) {
            if (! in_array($this->perPage, self::PER_PAGE_OPTIONS, true)) {
                $this->perPage = 25;
            }
            $this->resetPage(self::PAGE);
        }
    }

    /** Klik w nagłówek: ta sama kolumna odwraca kierunek, nowa zaczyna od największych (nazwa i numer od początku). */
    public function sortBy(string $column): void
    {
        if (! isset(self::SORTS[$column])) {
            return;
        }
        $this->dir = $this->sort === $column ? ($this->dir === 'desc' ? 'asc' : 'desc') : (in_array($column, ['name', 'number'], true) ? 'asc' : 'desc');
        $this->sort = $column;
        $this->resetPage(self::PAGE);
    }

    /** Przycisk zawodnika: dodaje go do wybranych albo zdejmuje. */
    public function togglePlayer(int $id): void
    {
        $this->picked = in_array($id, $this->picked, true)
            ? array_values(array_diff($this->picked, [$id]))
            : [...$this->picked, $id];
        $this->resetPage(self::PAGE);
    }

    /** Klik w zawodnika: arkusz z drużynami, które go wystawiały. */
    public function showOwners(int $playerId): void
    {
        $this->ownersOf = $playerId;
        $this->dispatch('ui-sheet', name: 'player-owners');
    }

    /** Zawodnik z arkusza „Kto ma zawodnika”. */
    #[Computed]
    public function ownersPlayer(): ?LechPlayer
    {
        return $this->ownersOf ? LechPlayer::find($this->ownersOf) : null;
    }

    /**
     * Drużyny, które wystawiały zawodnika (wybrany sezon albo wszystkie): doświadczenie, potem % wygranych, potem dorobek.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function owners(): array
    {
        if (! $this->ownersOf) {
            return [];
        }

        return GameStars::query($this->season ?: null)
            ->where('s.lech_player_id', $this->ownersOf)
            ->orderByDesc('s.experience')
            ->orderByRaw('CASE WHEN s.win_pct IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('s.win_pct')->orderByDesc('s.contribution')->orderBy('s.fielded')
            ->limit(100)->get()
            ->values()->map(fn ($row, $i) => $this->decorate($row, $i + 1))->all();
    }

    /** Wybór drużyny do porównania z listy podpowiedzi. */
    public function compareWith(int $userId): void
    {
        $this->compareId = $userId;
        $this->compareSearch = '';
        $this->clubs = 'compare';
        $this->resetPage(self::PAGE);
    }

    public function clearFilters(): void
    {
        $this->reset('position', 'clubs', 'compareId', 'compareSearch', 'picked', 'minGames', 'search', 'sort', 'dir', 'academy');
        $this->resetPage(self::PAGE);
    }

    /** Sezony z rozliczonymi kolejkami, od najnowszego. @return Collection<int, Season> */
    #[Computed]
    public function seasons(): Collection
    {
        $ids = Matchday::where('status', MatchdayStatus::Played->value)->distinct()->pluck('season_id');

        return Season::whereIn('id', $ids)->orderByDesc('number')->get();
    }

    /** Zawodnicy do przycisków filtra: kadra bez niedostępnych plus ci, którzy mają liczby, według pozycji i numeru. @return Collection<int, LechPlayer> */
    #[Computed]
    public function squad(): Collection
    {
        $order = array_flip(PlayerPosition::values());
        $withStats = \Illuminate\Support\Facades\DB::table('star_stats')->where('season_id', 0)->distinct()->pluck('lech_player_id');

        return \App\Support\Squad::available()
            ->concat(LechPlayer::whereIn('id', $withStats)->get())
            ->unique('id')
            ->sortBy(fn (LechPlayer $p) => [$order[$p->position->value] ?? 9, $p->number ?? 999])
            ->values();
    }

    /** Podpowiedzi drużyn do porównania (od 2 liter). @return Collection<int, User> */
    #[Computed]
    public function compareOptions(): Collection
    {
        $needle = trim($this->compareSearch);
        if (mb_strlen($needle) < 2) {
            return collect();
        }

        return User::query()
            ->whereIn('id', \Illuminate\Support\Facades\DB::table('star_stats')->where('season_id', 0)->select('user_id'))
            ->where(fn ($q) => $q->where('team_name', 'like', '%'.$needle.'%')->orWhere('name', 'like', '%'.$needle.'%'))
            ->when(auth()->id(), fn ($q, $me) => $q->whereKeyNot($me))
            ->orderBy('team_name')
            ->limit(8)
            ->get(['id', 'name', 'team_name']);
    }

    #[Computed]
    public function compareUser(): ?User
    {
        return $this->compareId ? User::find($this->compareId, ['id', 'name', 'team_name']) : null;
    }

    /**
     * Wiersz zapytania GameStars z danymi do widoku (pozycja jako enum, adres profilu drużyny).
     *
     * @return array<string, mixed>
     */
    private function decorate(object $row, int $rank = 0): array
    {
        $data = (array) $row;

        return [
            'rank' => $rank,
            'url' => route('team.show', (int) $data['user_id']),
            'user_id' => (int) $data['user_id'],
            'player_id' => (int) $data['player_id'],
            'name' => (string) $data['name'],
            'number' => $data['number'] !== null ? (int) $data['number'] : null,
            'position' => PlayerPosition::from((string) $data['position']),
            'academy' => (bool) $data['is_academy'],
            'club' => (string) $data['club'],
            'won' => (int) $data['won'],
            'games' => (int) $data['games'],
            'win_pct' => $data['win_pct'] !== null ? (float) $data['win_pct'] : null,
        ] + array_map(fn ($v) => $v + 0, array_intersect_key($data, array_flip(['fielded', 'goals', 'assists', 'clean_sheets', 'attack', 'defense', 'contribution', 'experience'])));
    }

    /** Liczby do banera i liderzy (bez filtrów poza sezonem). @return array{count: int, goals: int, leaders: array<string, array<string, mixed>|null>} */
    #[Computed]
    public function summary(): array
    {
        return GameStars::summary($this->season ?: null);
    }

    /** Strona tabeli: filtry, sortowanie i stronicowanie robi baza na gotowych sumach (star_stats). */
    #[Computed]
    public function pageItems(): LengthAwarePaginator
    {
        $me = (int) auth()->id();
        $needle = mb_strtolower(trim($this->search));
        $sortKey = isset(self::SORTS[$this->sort]) ? $this->sort : 'experience';
        $dir = $this->dir === 'asc' ? 'asc' : 'desc';

        $query = GameStars::query($this->season ?: null)
            ->when($this->position !== '', fn ($q) => $q->where('s.position', $this->position))
            ->when($this->clubs === 'mine', fn ($q) => $q->where('s.user_id', $me))
            ->when($this->clubs === 'compare', fn ($q) => $q->whereIn('s.user_id', array_filter([$me, $this->compareId])))
            ->when($this->picked !== [], fn ($q) => $q->whereIn('s.lech_player_id', $this->picked))
            ->when($this->minGames > 1, fn ($q) => $q->where('s.fielded', '>=', $this->minGames))
            ->when($this->academy === 1, fn ($q) => $q->where('lp.is_academy', true))
            ->when(mb_strlen($needle) >= 2, fn ($q) => $q->where(fn ($w) => $w->whereRaw('LOWER(lp.name) LIKE ?', ['%'.$needle.'%'])
                ->orWhereRaw('LOWER(u.team_name) LIKE ?', ['%'.$needle.'%'])))
            // Brak procentu (bez meczów) zawsze na końcu; remisy: doświadczenie, % wygranych, dorobek (malejąco), występy (rosnąco), nazwisko.
            ->when($sortKey === 'win_pct', fn ($q) => $q->orderByRaw('CASE WHEN s.win_pct IS NULL THEN 1 ELSE 0 END'))
            ->orderBy(self::SORTS[$sortKey], $dir)
            ->when($sortKey !== 'experience', fn ($q) => $q->orderByDesc('s.experience'))
            ->when($sortKey !== 'win_pct', fn ($q) => $q->orderByRaw('CASE WHEN s.win_pct IS NULL THEN 1 ELSE 0 END')->orderByDesc('s.win_pct'))
            ->orderByDesc('s.contribution')->orderBy('s.fielded')->orderBy('lp.name');

        $paginator = $query->paginate($this->perPage, ['*'], self::PAGE);
        $offset = ($paginator->currentPage() - 1) * $paginator->perPage();
        $paginator->setCollection($paginator->getCollection()->values()->map(fn ($row, $i) => $this->decorate($row, $offset + $i + 1)));

        return $paginator;
    }

    /**
     * Liderzy wybranego sezonu: gole, asysty, czyste konta, dorobek, procent wygranych (min. 5 meczów).
     *
     * @return array<int, array{label: string, icon: string, value: string, row: array<string, mixed>}>
     */
    #[Computed]
    public function leaders(): array
    {
        $labels = [
            'goals' => [__('Top scorer'), 'fire'],
            'assists' => [__('Top assister'), 'hand-raised'],
            'clean_sheets' => [__('Most clean sheets'), 'shield-check'],
            'contribution' => [__('Best contribution'), 'star'],
            'win_pct' => [__('Best win rate'), 'trophy'],
        ];
        $out = [];
        foreach ($labels as $key => [$label, $icon]) {
            $best = $this->summary['leaders'][$key] ?? null;
            if ($best) {
                $row = $this->decorate((object) $best);
                $value = $key === 'win_pct' ? \App\Support\ClubStats::format((float) $row['win_pct']).'%' : \App\Support\ClubStats::format($row[$key]);
                $out[] = ['label' => $label, 'icon' => $icon, 'value' => $value, 'row' => $row];
            }
        }

        return $out;
    }

    public function isFiltered(): bool
    {
        return $this->position !== '' || $this->clubs !== 'all' || $this->picked !== [] || $this->minGames > 1 || $this->academy === 1 || mb_strlen(trim($this->search)) >= 2;
    }
}; ?>

@php
    $me = auth()->id();
    // Numer na klubowej karcie (jedna barwa dla wszystkich pozycji), jak w „Mojej kadrze”
    $posTone = \App\Enums\PlayerPosition::tones();
    // Czyste konta i punkty obrony liczą się tylko bramkarzom i obrońcom
    $sheetPositions = ['goalkeeper', 'defender'];
    $cols = [
        'fielded' => [__('Apps'), __('Appearances: matches in which the club fielded the player')],
        'goals' => ['G', __('Goals')],
        'assists' => ['A', __('Assists')],
        'clean_sheets' => [__('CS'), __('Clean sheets')],
        'attack' => [__('Att.'), __('Attack points')],
        'defense' => [__('Def.'), __('Defence points')],
        'contribution' => [__('Contr.'), __('Attack points + defence points')],
        'experience' => [__('Exp.'), __('Experience')],
        'win_pct' => [__('Win %'), __('Won matches of the club in which the player was fielded')],
    ];
    $fmt = fn ($v) => \App\Support\ClubStats::format($v);
    $seasonTitle = $season ? $this->seasons->firstWhere('id', $season)?->title : __('All seasons');
    $compareName = $this->compareUser ? ($this->compareUser->team_name ?: $this->compareUser->name) : null;
@endphp

<div class="flex w-full flex-col gap-6">
    <x-page-banner :eyebrow="__('Lech players in the clubs')" :title="__('Game stars')"
        :subtitle="__('Compare your Lech players with those of other clubs: every club has its own numbers, counted from the matchdays in which it fielded the player.')">
        <x-slot:aside>
            <div class="grid grid-cols-2 gap-2 text-center">
                <div class="rounded-xl bg-white/10 px-4 py-2">
                    <div class="text-2xl font-black tabular-nums">{{ $this->summary['count'] }}</div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider opacity-75">{{ __('Players in clubs') }}</div>
                </div>
                <div class="rounded-xl bg-white/10 px-4 py-2">
                    <div class="text-2xl font-black tabular-nums">{{ $this->summary['goals'] }}</div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider opacity-75">{{ __('Goals') }}</div>
                </div>
            </div>
        </x-slot:aside>
    </x-page-banner>

    @if ($this->summary['count'] === 0 && ! $season)
        <x-ui.card>
            <x-ui.text>{{ __('The stars appear after the first settled matchday with fielded players.') }}</x-ui.text>
        </x-ui.card>
    @else
        {{-- Liderzy sezonu --}}
        @if (count($this->leaders) > 0)
            <div class="grid grid-cols-2 gap-3 md:grid-cols-3 lg:grid-cols-5">
                @foreach ($this->leaders as $leader)
                    @php
                        $row = $leader['row'];
                    @endphp
                    <div wire:key="leader-{{ $loop->index }}" class="lech-banner relative overflow-hidden rounded-2xl p-4 text-white shadow-md {{ $loop->last ? 'col-span-2 md:col-span-1' : '' }}">
                        <span class="pointer-events-none absolute -bottom-3 -right-1 select-none text-7xl font-black leading-none text-white/10 tabular-nums">{{ $row['number'] }}</span>
                        <div class="relative flex items-center gap-1.5 text-[10px] font-semibold uppercase tracking-wider text-lech-200">
                            <x-ui.icon :name="$leader['icon']" variant="micro" />{{ $leader['label'] }}
                        </div>
                        <div class="relative mt-2 text-3xl font-black tabular-nums">{{ $leader['value'] }}</div>
                        <div class="relative mt-1 truncate font-bold">{{ $row['name'] }}</div>
                        <a href="{{ $row['url'] }}" wire:navigate class="relative block truncate text-xs text-white/70 hover:text-white hover:underline">{{ $row['club'] }}</a>
                    </div>
                @endforeach
            </div>
        @endif

        {{-- Filtry --}}
        <div class="space-y-3 rounded-2xl border border-ui-line bg-ui-surface p-4">
            <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" clearable :placeholder="__('Search player or club (min. 2 letters)')" />

            <div class="flex flex-wrap items-center gap-3">
                {{-- Drużyny: wszystkie, moja, porównanie --}}
                <div class="inline-flex rounded-full bg-ui-raised p-1">
                    <button type="button" wire:click="$set('clubs', 'all')"
                        class="{{ $clubs === 'all' ? 'bg-club text-club-ink shadow' : 'text-ui-muted hover:text-lech-700' }} rounded-full px-3 py-1 text-xs font-bold transition">{{ __('All teams') }}</button>
                    @auth
                        <button type="button" wire:click="$set('clubs', 'mine')"
                            class="{{ $clubs === 'mine' ? 'bg-club text-club-ink shadow' : 'text-ui-muted hover:text-lech-700' }} rounded-full px-3 py-1 text-xs font-bold transition">{{ __('My team') }}</button>
                    @endauth
                    @if ($compareName)
                        <button type="button" wire:click="$set('clubs', 'compare')"
                            class="{{ $clubs === 'compare' ? 'bg-club text-club-ink shadow' : 'text-ui-muted hover:text-lech-700' }} max-w-48 truncate rounded-full px-3 py-1 text-xs font-bold transition">{{ auth()->check() ? __('Me vs :team', ['team' => $compareName]) : $compareName }}</button>
                    @endif
                </div>
                {{-- Porównanie z drużyną: wpisywana nazwa i podpowiedzi --}}
                <div class="relative w-full sm:w-64">
                    <x-ui.input size="sm" wire:model.live.debounce.300ms="compareSearch" icon="arrows-right-left" clearable :placeholder="__('Compare with a team…')" />
                    @if ($this->compareOptions->isNotEmpty())
                        <div class="absolute inset-x-0 top-full z-20 mt-1 overflow-hidden rounded-xl border border-ui-line bg-ui-surface shadow-lg">
                            @foreach ($this->compareOptions as $option)
                                <button type="button" wire:click="compareWith({{ $option->id }})" wire:key="cmp-{{ $option->id }}"
                                    class="block w-full truncate px-3 py-2 text-left text-sm hover:bg-lech-50 dark:hover:bg-white/5">
                                    <span class="font-semibold">{{ $option->team_name ?: $option->name }}</span>
                                    <span class="text-xs text-ui-muted">{{ $option->name }}</span>
                                </button>
                            @endforeach
                        </div>
                    @endif
                </div>
                <span class="ms-auto text-sm text-ui-muted">{{ trans_choice(':count player found|:count players found', $this->pageItems->total(), ['count' => $this->pageItems->total()]) }}</span>
                @if ($this->isFiltered())
                    <x-ui.btn size="xs" variant="ghost" icon="x-mark" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.btn>
                @endif
            </div>

            {{-- Zawodnicy: przyciski, można wybrać kilku --}}
            <div x-data="{ show: {{ $picked !== [] ? 'true' : 'false' }} }" class="border-t border-ui-line pt-3">
                <button type="button" x-on:click="show = ! show" class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-ui-muted hover:text-lech-700">
                    <x-ui.icon name="chevron-right" variant="micro" class="transition" x-bind:class="show && 'rotate-90'" />
                    {{ __('Players') }}
                    @if ($picked !== [])
                        <span class="rounded-full bg-club text-club-ink px-1.5 text-[10px]">{{ count($picked) }}</span>
                    @endif
                </button>
                <div x-show="show" x-collapse x-cloak class="mt-2 flex flex-wrap gap-1.5">
                    @foreach ($this->squad as $player)
                        @php
                            $on = in_array($player->id, $picked, true);
                        @endphp
                        <button type="button" wire:click="togglePlayer({{ $player->id }})" wire:key="pick-{{ $player->id }}" title="{{ $player->position->label() }}"
                            class="{{ $on ? 'border-lech-700 bg-club text-club-ink shadow' : 'border-ui-line bg-ui-surface text-ui-ink hover:border-lech-400' }} inline-flex items-center gap-1.5 rounded-full border py-0.5 pe-2.5 ps-0.5 text-xs font-semibold transition">
                            <span class="{{ $posTone[$player->position->value] }} grid size-5 place-items-center rounded-full text-[10px] font-black tabular-nums">{{ $player->number ?? '–' }}</span>
                            {{ $player->name }}
                        </button>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_15rem]">
        {{-- Tabela (mniejsza, obok przyciski filtrów) --}}
        <div class="min-w-0 space-y-4">
        <x-lech-panel :title="__('Game stars') . ' – ' . $seasonTitle" :subtitle="__('Click a column to sort.')" icon="star" flush>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[42rem] text-[13px]">
                    <thead class="bg-zinc-50 text-[11px] font-bold uppercase tracking-wider text-ui-muted dark:bg-white/5">
                        <tr>
                            <th class="w-12 ps-4 pe-2 py-2 text-left">#</th>
                            @foreach (['number' => ['Nr', __('Number'), 'text-center w-10'], 'name' => [__('Footballer'), __('Player and club'), 'text-left']] as $sortKey => [$short, $long, $align])
                                <th class="{{ $align }} px-1.5 py-1.5" title="{{ $long }}">
                                    <button type="button" wire:click="sortBy('{{ $sortKey }}')" class="{{ $sort === $sortKey ? 'text-club' : '' }} inline-flex items-center gap-1 uppercase hover:text-club">
                                        {{ $short }}@if ($sort === $sortKey)<span class="text-[9px]">{{ $dir === 'asc' ? '▲' : '▼' }}</span>@endif
                                    </button>
                                </th>
                            @endforeach
                            @foreach ($cols as $col => [$short, $long])
                                <th class="px-1.5 py-1.5 text-right last:pe-4" title="{{ $long }}">
                                    <button type="button" wire:click="sortBy('{{ $col }}')" class="{{ $sort === $col ? 'text-club' : '' }} inline-flex items-center gap-1 uppercase hover:text-club">
                                        @if ($sort === $col)<span class="text-[9px]">{{ $dir === 'asc' ? '▲' : '▼' }}</span>@endif{{ $short }}
                                    </button>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ui-line">
                        @forelse ($this->pageItems as $row)
                            @php
                                $mine = $me && $row['user_id'] === (int) $me;
                                $rival = $clubs === 'compare' && $row['user_id'] === $compareId;
                                $sheets = in_array($row['position']->value, $sheetPositions, true);
                                $pct = $row['win_pct'];
                                $pctTone = $pct === null ? 'text-zinc-400' : ($pct > 65 ? 'text-green-600 dark:text-green-400' : ($pct >= 35 ? 'text-yellow-600 dark:text-yellow-400' : 'text-red-600 dark:text-red-400'));
                            @endphp
                            <tr wire:key="star-{{ $row['user_id'] }}-{{ $row['player_id'] }}" class="{{ $mine ? 'bg-amber-50 dark:bg-amber-500/10' : ($rival ? 'bg-sky-50 dark:bg-sky-500/10' : '') }} transition hover:bg-lech-50/70 dark:hover:bg-white/5">
                                <td class="ps-3 pe-1.5 py-1.5">
                                    <span class="{{ $row['rank'] <= 3 ? 'bg-amber-100 text-amber-900 dark:bg-amber-500/20 dark:text-amber-200' : 'bg-ui-raised text-ui-muted' }} grid size-6 place-items-center rounded-full text-[10px] font-black tabular-nums">{{ $row['rank'] }}</span>
                                </td>
                                <td class="px-1.5 py-1.5 text-center">
                                    <span class="{{ $posTone[$row['position']->value] }} mx-auto grid size-7 place-items-center rounded-lg text-[11px] font-black tabular-nums" title="{{ $row['position']->label() }}">{{ $row['number'] ?? '–' }}</span>
                                </td>
                                <td class="px-1.5 py-1.5">
                                    <button type="button" wire:click="showOwners({{ $row['player_id'] }})" title="{{ __('Who has :player?', ['player' => $row['name']]) }}"
                                        class="flex items-center gap-1.5 whitespace-nowrap font-semibold text-ui-ink hover:text-club hover:underline">
                                        {{ $row['name'] }}
                                        <span class="pos-tag">{{ $row['position']->short() }}</span>
                                        @if ($row['academy'])
                                            <x-ui.icon name="academic-cap" variant="micro" class="shrink-0 text-lech-600 dark:text-lech-300" title="{{ __('Academy') }}" />
                                        @endif
                                    </button>
                                    <a href="{{ $row['url'] }}" wire:navigate class="block max-w-48 truncate text-xs text-ui-muted hover:text-club hover:underline">{{ $row['club'] }}</a>
                                </td>
                                @foreach ($cols as $col => $label)
                                    @php
                                        $value = $row[$col];
                                    @endphp
                                    <td class="{{ $col === 'contribution' ? 'font-bold text-club' : '' }} px-1.5 py-1.5 text-right tabular-nums last:pe-4">
                                        @if (in_array($col, ['clean_sheets', 'defense'], true) && ! $sheets)
                                            <span class="text-zinc-300 dark:text-zinc-600">·</span>
                                        @elseif ($col === 'win_pct')
                                            <span class="{{ $pctTone }} font-semibold" title="{{ __(':won of :games', ['won' => $row['won'], 'games' => $row['games']]) }}">{{ $value === null ? '—' : $fmt($value) . '%' }}</span>
                                        @elseif ($col === 'experience')
                                            {{ \App\Support\ClubStats::experience($value) }}
                                        @else
                                            <span class="{{ $value ? '' : 'text-zinc-300 dark:text-zinc-600' }}">{{ $fmt($value) }}</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @empty
                            <tr>
                                <td colspan="12" class="px-4 py-8 text-center text-sm text-ui-muted">{{ __('No players match the filters.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- Legenda: kolor numeru = pozycja, biret = wychowanek --}}
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-ui-line px-4 py-2.5 text-xs text-ui-muted">
                @foreach (PlayerPosition::cases() as $pos)
                    <span class="inline-flex items-center gap-1.5"><span class="{{ $posTone[$pos->value] }} size-3 rounded"></span>{{ $pos->label() }}</span>
                @endforeach
                <span class="inline-flex items-center gap-1.5"><x-ui.icon name="academic-cap" variant="micro" class="text-lech-600 dark:text-lech-300" />{{ __('Academy') }}</span>
                <span class="inline-flex items-center gap-1.5"><span class="text-zinc-300">·</span>{{ __('Clean sheets and defence points count only for goalkeepers and defenders') }}</span>
                @if ($clubs === 'compare')
                    <span class="inline-flex items-center gap-1.5"><span class="size-3 rounded bg-amber-100"></span>{{ __('My team') }}</span>
                    <span class="inline-flex items-center gap-1.5"><span class="size-3 rounded bg-sky-100"></span>{{ $compareName }}</span>
                @endif
            </div>
        </x-lech-panel>

        {{ $this->pageItems->links() }}
        </div>

        {{-- Filtry przyciskami obok tabeli (na telefonie pod spodem) --}}
        <aside class="order-first space-y-4 rounded-2xl border border-ui-line bg-ui-surface p-4 lg:sticky lg:top-4 lg:order-none">
            @php
                $pill = fn (bool $on) => ($on ? 'border-lech-600 bg-lech-50 font-semibold text-club dark:bg-lech-950/50' : 'border-ui-line text-ui-ink hover:border-zinc-300') . ' rounded-full border px-3 py-1 text-xs transition';
                $groups = [
                    [__('Season'), 'season', [0 => __('All seasons')] + $this->seasons->mapWithKeys(fn ($s) => [$s->id => $s->title])->all(), $season],
                    [__('Position'), 'position', ['' => __('Everyone')] + collect(PlayerPosition::cases())->mapWithKeys(fn ($pos) => [$pos->value => $pos->label()])->all(), $position],
                    [__('Academy'), 'academy', [0 => __('Everyone'), 1 => __('Academy only')], $academy],
                    [__('Appearances'), 'minGames', [1 => __('Any'), 3 => __('min. :count', ['count' => 3]), 5 => __('min. :count', ['count' => 5]), 10 => __('min. :count', ['count' => 10]), 20 => __('min. :count', ['count' => 20])], $minGames],
                    [__('Per page'), 'perPage', [25 => 25, 50 => 50, 100 => 100], $perPage],
                ];
            @endphp
            @foreach ($groups as [$groupLabel, $model, $options, $current])
                <div wire:key="filter-{{ $model }}">
                    <p class="mb-1.5 text-[11px] font-bold uppercase tracking-wider text-ui-muted">{{ $groupLabel }}</p>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ($options as $optionValue => $optionLabel)
                            <button type="button" wire:click="$set('{{ $model }}', @js($optionValue))" aria-pressed="{{ (string) $current === (string) $optionValue ? 'true' : 'false' }}"
                                class="{{ $pill((string) $current === (string) $optionValue) }}">
                                @if ($model === 'academy' && $optionValue === 1)<x-ui.icon name="academic-cap" variant="micro" class="-ms-0.5 me-0.5 inline size-3.5" />@endif{{ $optionLabel }}
                            </button>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </aside>
        </div>
        <x-ui.text class="text-xs">{{ __('Only players\' teams are listed (no bots). Appearances count matches that took place (Legends League: each duel). Win % = won matches of the team in the competition type in which the player was fielded; a cup draw decided by tip time counts as a win or a loss.') }}</x-ui.text>
    @endif
    {{-- Kto ma zawodnika: drużyny, które go wystawiały --}}
    <x-ui.sheet name="player-owners" wide>
        @if ($player = $this->ownersPlayer)
            <div class="flex items-center gap-3">
                <span class="{{ $posTone[$player->position->value] }} grid size-11 shrink-0 place-items-center rounded-xl text-base font-black tabular-nums">{{ $player->number ?? '–' }}</span>
                <div class="min-w-0">
                    <h2 class="truncate font-display text-xl font-extrabold">{{ __('Who has :player?', ['player' => $player->name]) }}</h2>
                    <p class="text-xs text-ui-muted">{{ $seasonTitle }} · {{ trans_choice(':count team|:count teams', count($this->owners)) }} · {{ __('sorted by experience, then win %, then contribution') }}</p>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-[13px]">
                    <thead class="text-[11px] font-bold uppercase tracking-wider text-ui-muted">
                        <tr>
                            <th class="py-1.5 pe-2 text-left">#</th>
                            <th class="px-1.5 py-1.5 text-left">{{ __('Team') }}</th>
                            <th class="px-1.5 py-1.5 text-right" title="{{ __('Experience') }}">{{ __('Exp.') }}</th>
                            <th class="px-1.5 py-1.5 text-right" title="{{ __('Won matches of the club in which the player was fielded') }}">{{ __('Win %') }}</th>
                            <th class="px-1.5 py-1.5 text-right" title="{{ __('Attack points + defence points') }}">{{ __('Contr.') }}</th>
                            <th class="py-1.5 ps-1.5 text-right" title="{{ __('Appearances: matches in which the club fielded the player') }}">{{ __('Apps') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ui-line">
                        @forelse ($this->owners as $owner)
                            <tr wire:key="owner-{{ $owner['user_id'] }}" class="{{ $me && $owner['user_id'] === (int) $me ? 'bg-amber-50 dark:bg-amber-500/10' : '' }}">
                                <td class="py-1.5 pe-2"><span class="{{ $owner['rank'] <= 3 ? 'bg-amber-100 text-amber-900 dark:bg-amber-500/20 dark:text-amber-200' : 'bg-ui-raised text-ui-muted' }} grid size-6 place-items-center rounded-full text-[10px] font-black tabular-nums">{{ $owner['rank'] }}</span></td>
                                <td class="max-w-0 px-1.5 py-1.5"><a href="{{ $owner['url'] }}" wire:navigate class="block truncate font-semibold hover:text-club hover:underline">{{ $owner['club'] }}</a></td>
                                <td class="px-1.5 py-1.5 text-right font-bold tabular-nums text-club">{{ \App\Support\ClubStats::experience($owner['experience']) }}</td>
                                <td class="px-1.5 py-1.5 text-right tabular-nums" title="{{ __(':won of :games', ['won' => $owner['won'], 'games' => $owner['games']]) }}">{{ $owner['win_pct'] === null ? '—' : $fmt($owner['win_pct']) . '%' }}</td>
                                <td class="px-1.5 py-1.5 text-right tabular-nums">{{ $fmt($owner['contribution']) }}</td>
                                <td class="py-1.5 ps-1.5 text-right tabular-nums text-ui-muted">{{ $fmt($owner['fielded']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-6 text-center text-sm text-ui-muted">{{ __('No team has fielded this player yet.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @else
            <div class="py-8 text-center text-sm text-ui-muted" wire:loading.remove>{{ __('No team has fielded this player yet.') }}</div>
        @endif
    </x-ui.sheet>
</div>
