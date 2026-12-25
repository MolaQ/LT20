<?php

use App\Actions\Competitions\BuildCompetitions;
use App\Actions\Competitions\DrawSwissRound;
use App\Enums\CompetitionType;
use App\Enums\Permission;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\Season;
use App\Support\CupBracket;
use App\Support\Standings;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Terminarz wszystkich rozgrywek sezonu (regulamin, punkt 4 i 7):
 *  - ligi i rozgrywki ręczne z 10 zespołami: 9 kolejek po 5 meczów (plansza z kolejkami),
 *  - Puchar Polski: stała drabinka 512 zespołów, 9 rund (lista meczów wybranej rundy),
 *  - Liga podwórkowa: system szwajcarski, pary losuje się rundami przyciskiem "Losuj rundę".
 * Podgląd: season-list. Losowanie rundy i generowanie brakujących rozgrywek: season-edit.
 * Nowy wygląd (2.12.2026): baner z liczbami sezonu, statystyki wybranych rozgrywek (bilans gospodarzy i gości,
 * gole na mecz, najwyższe zwycięstwo), mini tabela przy planszy kolejek, rundy jako przyciski, filtr rozegranych
 * i wyszukiwarka zespołu, która pokazuje jego mecze we wszystkich rozgrywkach sezonu.
 */
new class extends Component {
    use WithPagination;

    #[Url(as: 'season', except: 0)]
    public int $seasonId = 0;

    // Wybrane rozgrywki: league-1..league-10, cup, swiss albo c-ID (rozgrywki ręczne).
    #[Url(as: 'c', except: 'league-1')]
    public string $key = 'league-1';

    // Wybrana runda (puchar i liga szwajcarska).
    #[Url(as: 'round', except: 1)]
    public int $round = 1;

    // Filtr meczów rundy: '' wszystkie, 'played' rozegrane, 'open' do rozegrania.
    #[Url(as: 'state', except: '')]
    public string $state = '';

    // Wyszukiwarka zespołu w całym sezonie.
    #[Url(as: 'team', except: '')]
    public string $team = '';

    public function mount(): void
    {
        if (!Season::whereKey($this->seasonId)->exists()) {
            $this->seasonId = Season::current()?->id ?? (int) Season::orderByDesc('number')->value('id');
        }
    }

    public function render(): View
    {
        return $this->view()->title(__('Fixtures'));
    }

    public function updatedSeasonId(): void
    {
        $this->reset('round');
        $this->resetPage('matchesPage');
    }

    public function updatedKey(): void
    {
        $this->reset('round');
        $this->resetPage('matchesPage');
    }

    public function updatedRound(): void
    {
        $this->resetPage('matchesPage');
    }

    public function updatedState(): void
    {
        $this->resetPage('matchesPage');
    }

    /* ==================================================================
     | DANE DO WIDOKU
     * ================================================================*/

    #[Computed]
    public function seasons()
    {
        return Season::orderByDesc('number')->get();
    }

    #[Computed]
    public function season(): ?Season
    {
        return Season::find($this->seasonId);
    }

    /** Rozgrywki sezonu do listy wyboru: klucz => nazwa (ligi, puchar, podwórkowa, ręczne). */
    #[Computed]
    public function options(): array
    {
        $options = [];

        foreach (Competition::where('season_id', $this->seasonId)->orderBy('tier')->orderBy('division')->orderBy('id')->get() as $competition) {
            $options[$this->keyOf($competition)] = $competition->name;
        }

        return $options;
    }

    #[Computed]
    public function competition(): ?Competition
    {
        $key = array_key_exists($this->key, $this->options) ? $this->key : array_key_first($this->options);

        if ($key === null) {
            return null;
        }

        return Competition::where('season_id', $this->seasonId)->get()->first(fn(Competition $c) => $this->keyOf($c) === $key);
    }

    /** Czy to rozgrywki z planszą kolejek (ligi 10 zespołów)? */
    #[Computed]
    public function isBoard(): bool
    {
        return (bool) $this->competition?->type->isRoundRobin();
    }

    /** Czy to rozgrywki z listą meczów rundy (puchar, liga szwajcarska, puchary europejskie)? */
    #[Computed]
    public function isRoundList(): bool
    {
        return in_array($this->competition?->type, [CompetitionType::Cup, CompetitionType::Swiss], true)
            || (bool) $this->competition?->type->isEuropean();
    }

    #[Computed]
    public function entryCount(): int
    {
        return $this->competition ? $this->competition->entries()->count() : 0;
    }

    /** Uczestnicy małych rozgrywek (liga, rozgrywki ręczne) według rozstawienia. */
    #[Computed]
    public function entries()
    {
        if (!$this->competition || $this->isRoundList) {
            return collect();
        }

        return $this->competition
            ->entries()
            ->with(['seasonTeam.user:id,name,team_name', 'seasonTeam.bot:id,name'])
            ->get();
    }

    /** Plansza kolejek: [1 => [mecze], 2 => ...]. */
    #[Computed]
    public function rounds()
    {
        if (!$this->competition || !$this->isBoard) {
            return collect();
        }

        return $this->competition->fixtures()->with($this->sideRelations())->get()->groupBy('round');
    }

    /** Mecze wybranej rundy (puchar, liga szwajcarska), stronicowane. */
    #[Computed]
    public function roundFixtures()
    {
        if (!$this->competition || !$this->isRoundList) {
            return null;
        }

        return Fixture::query()->with($this->sideRelations())->where('competition_id', $this->competition->id)->where('round', $this->round)
            ->when($this->state === 'played', fn ($q) => $q->whereNotNull('home_goals'))
            ->when($this->state === 'open', fn ($q) => $q->whereNull('home_goals'))
            ->orderBy('id')->paginate(32, pageName: 'matchesPage');
    }

    /**
     * Liczby sezonu do banera: rozgrywki, mecze, rozegrane i gole.
     *
     * @return array{competitions: int, total: int, played: int, goals: int}
     */
    #[Computed]
    public function seasonStats(): array
    {
        $row = Fixture::whereIn('competition_id', Competition::where('season_id', $this->seasonId)->select('id'))
            ->toBase()
            ->selectRaw('count(*) as total, sum(case when home_goals is not null then 1 else 0 end) as played, sum(coalesce(home_goals, 0) + coalesce(away_goals, 0)) as goals')
            ->first();

        return [
            'competitions' => count($this->options),
            'total' => (int) ($row->total ?? 0),
            'played' => (int) ($row->played ?? 0),
            'goals' => (int) ($row->goals ?? 0),
        ];
    }

    /**
     * Statystyki wybranych rozgrywek: bilans gospodarzy i gości, gole i dwa wyróżnione mecze.
     *
     * @return array{total: int, played: int, home: int, draw: int, away: int, goals: int, biggest: ?Fixture, wildest: ?Fixture}
     */
    #[Computed]
    public function competitionStats(): array
    {
        $stats = ['total' => 0, 'played' => 0, 'home' => 0, 'draw' => 0, 'away' => 0, 'goals' => 0, 'biggest' => null, 'wildest' => null];
        if (!$this->competition) {
            return $stats;
        }

        // Surowe wiersze: w Pucharze Polski i Lidze podwórkowej to setki meczów.
        $rows = Fixture::where('competition_id', $this->competition->id)->toBase()->get(['id', 'home_goals', 'away_goals']);
        $biggest = $wildest = null;
        $bestDiff = $bestGoals = -1;
        foreach ($rows as $row) {
            $stats['total']++;
            if ($row->home_goals === null || $row->away_goals === null) {
                continue;
            }
            $home = (int) $row->home_goals;
            $away = (int) $row->away_goals;
            $stats['played']++;
            $stats['goals'] += $home + $away;
            $stats[$home > $away ? 'home' : ($home < $away ? 'away' : 'draw')]++;
            if (abs($home - $away) > $bestDiff) {
                [$bestDiff, $biggest] = [abs($home - $away), (int) $row->id];
            }
            if ($home + $away > $bestGoals) {
                [$bestGoals, $wildest] = [$home + $away, (int) $row->id];
            }
        }

        $notable = Fixture::with($this->sideRelations())->whereIn('id', array_filter([$biggest, $wildest]))->get()->keyBy('id');
        $stats['biggest'] = $biggest && $bestDiff > 0 ? $notable->get($biggest) : null;
        $stats['wildest'] = $wildest && $wildest !== $biggest && $bestGoals > 0 ? $notable->get($wildest) : null;

        return $stats;
    }

    /** Tabela planszy kolejek (ligi i rozgrywki 10-zespołowe). */
    #[Computed]
    public function table()
    {
        return $this->competition && $this->isBoard ? Standings::for($this->competition) : collect();
    }

    /** Numer najbliższej kolejki do rozegrania (zaznaczona na planszy). */
    #[Computed]
    public function nextRound(): ?int
    {
        return $this->matchdays->sortKeys()->first(fn (Matchday $m) => $m->status !== \App\Enums\MatchdayStatus::Played)?->number;
    }

    /**
     * Mecze zespołu z wyszukiwarki we wszystkich rozgrywkach sezonu (najwyżej 40).
     *
     * @return \Illuminate\Support\Collection<int, Fixture>
     */
    #[Computed]
    public function teamFixtures()
    {
        $search = trim($this->team);
        if (mb_strlen($search) < 2) {
            return collect();
        }

        $like = '%' . addcslashes($search, '%_\\') . '%';
        $matches = fn ($q) => $q->whereHas('seasonTeam', fn ($t) => $t
            ->whereHas('user', fn ($u) => $u->where('team_name', 'like', $like)->orWhere('name', 'like', $like))
            ->orWhereHas('bot', fn ($b) => $b->where('name', 'like', $like)));

        return Fixture::with([...$this->sideRelations(), 'competition:id,name,type'])
            ->whereIn('competition_id', Competition::where('season_id', $this->seasonId)->select('id'))
            ->where(fn ($q) => $q->whereHas('home', $matches)->orWhereHas('away', $matches))
            ->orderBy('competition_id')->orderBy('round')
            ->limit(40)->get();
    }

    /** Ostatnia wylosowana runda ligi szwajcarskiej (0 = żadna). */
    #[Computed]
    public function drawnRounds(): int
    {
        if (!$this->competition || $this->competition->type !== CompetitionType::Swiss) {
            return 0;
        }

        return (int) Fixture::where('competition_id', $this->competition->id)->max('round');
    }

    /** Mecze Lecha z kolejek sezonu (rywal i termin w nagłówku kolejki). */
    #[Computed]
    public function matchdays()
    {
        return Matchday::where('season_id', $this->seasonId)->get()->keyBy('number');
    }

    /** Brakujące rozgrywki automatyczne można wygenerować w zatwierdzonym i aktywnym sezonie. */
    #[Computed]
    public function canGenerate(): bool
    {
        return in_array($this->season?->status, [SeasonStatus::Approved, SeasonStatus::Active], true);
    }

    /* ==================================================================
     | AKCJE
     * ================================================================*/

    /** Losuje kolejną rundę ligi podwórkowej (rundy 2-9 według klasyfikacji z wyników). */
    public function drawRound(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $competition = $this->competition;

        if (!$competition || $competition->type !== CompetitionType::Swiss) {
            return;
        }

        $next = $this->drawnRounds + 1;
        $ranked = null;

        // Rundy 2-9 losujemy według klasyfikacji, więc poprzednia runda musi mieć wyniki.
        if ($next > 1) {
            $previous = $this->matchdays->get($next - 1);

            if (!$previous || $previous->status !== \App\Enums\MatchdayStatus::Played) {
                $this->dispatch('ui-toast', text: __('Enter the result of matchday :number first.', ['number' => $next - 1]), variant: 'warning');

                return;
            }

            $ranked = Standings::rankedEntryIds($competition);
        }

        try {
            $matches = app(DrawSwissRound::class)->handle($competition, $next, $ranked);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', text: $e->getMessage(), variant: 'warning');

            return;
        }

        $this->round = $next;
        unset($this->drawnRounds, $this->roundFixtures);
        $this->dispatch('ui-toast', text: __('Round :round drawn: :matches.', ['round' => $next, 'matches' => trans_choice(':count match|:count matches', $matches)]), variant: 'success');
    }

    /** Tworzy ligi, puchar i ligę podwórkową, których jeszcze brakuje (np. po aktualizacji aplikacji). */
    public function generateMissing(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if (!$this->canGenerate) {
            return;
        }

        try {
            app(BuildCompetitions::class)->handle($this->season);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', text: $e->getMessage(), variant: 'danger');

            return;
        }

        unset($this->options, $this->competition);
        $this->dispatch('ui-toast', text: __('Missing competitions generated.'), variant: 'success');
    }

    /* ==================================================================
     | POMOCNICZE
     * ================================================================*/

    private function keyOf(Competition $competition): string
    {
        return match ($competition->type) {
            CompetitionType::League => 'league-' . $competition->tier . ($competition->division ? '-' . $competition->division : ''),
            CompetitionType::Cup => 'cup',
            CompetitionType::Swiss => 'swiss',
            default => 'c-' . $competition->id,
        };
    }

    private function sideRelations(): array
    {
        return ['home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name'];
    }

    private function authorizeAbility(Permission $permission): void
    {
        abort_unless(auth()->user()?->can($permission->value), 403);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    @php
        $seasonStats = $this->seasonStats;
        // Nazwa strony meczu: zespół, miejsce z drabinki albo wirtualny rywal.
        $side = fn ($entry, $seat) => $entry?->seasonTeam?->name ?? ($seat ? __('Seat :number', ['number' => $seat]) : \App\Models\Fixture::virtualOpponent());
    @endphp

    <x-admin-hero :title="__('Fixtures')" icon="calendar-days"
        :subtitle="__('Leagues, Puchar Polski, Liga podwórkowa and the competitions created by hand.')"
        :eyebrow="$this->season ? $this->season->title . ' · ' . $this->season->status->label() : null">
        @if ($this->season && $seasonStats['total'] > 0)
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <x-admin-hero-stat :label="__('Competitions')" :value="$seasonStats['competitions']" />
                <x-admin-hero-stat :label="__('Matches')" :value="number_format($seasonStats['total'], 0, ',', ' ')" />
                <x-admin-hero-stat :label="__('Played matches')" :value="number_format($seasonStats['played'], 0, ',', ' ')"
                    :percent="$seasonStats['played'] * 100 / max(1, $seasonStats['total'])" />
                <x-admin-hero-stat :label="__('Goals per match')"
                    :value="$seasonStats['played'] ? number_format($seasonStats['goals'] / $seasonStats['played'], 2, ',', '') : '—'" />
            </div>
        @endif
    </x-admin-hero>

    <div class="flex flex-wrap items-end gap-3">
        @if ($this->seasons->count() > 1)
            <div class="w-full sm:w-56">
                <x-ui.select wire:model.live="seasonId" :label="__('Season')">
                    @foreach ($this->seasons as $option)
                        <x-ui.select.option :value="$option->id">{{ $option->title }} ({{ $option->status->label() }})</x-ui.select.option>
                    @endforeach
                </x-ui.select>
            </div>
        @endif
        @if ($this->competition)
            <div class="w-full sm:w-72">
                <x-ui.select wire:model.live="key" :label="__('Competition')">
                    @foreach ($this->options as $optionKey => $optionName)
                        <x-ui.select.option :value="$optionKey">{{ $optionName }}</x-ui.select.option>
                    @endforeach
                </x-ui.select>
            </div>
            {{-- Wyszukiwarka zespołu: jego mecze we wszystkich rozgrywkach sezonu --}}
            <div class="w-full sm:ms-auto sm:w-72">
                <x-ui.input wire:model.live.debounce.300ms="team" icon="magnifying-glass" :placeholder="__('Find a team in this season...')" :aria-label="__('Find a team')" />
            </div>
        @endif
    </div>

    @if (!$this->season)
        <x-ui.card class="space-y-4">
            <x-ui.heading>{{ __('Create a season first.') }}</x-ui.heading>
            <div>
                <x-ui.btn variant="primary" :href="route('dashboard.seasons')" wire:navigate>{{ __('Go to season setup') }}</x-ui.btn>
            </div>
        </x-ui.card>
    @elseif (!$this->competition)
        <x-ui.card class="space-y-4">
            <x-ui.heading>{{ __('No fixtures yet.') }}</x-ui.heading>
            <x-ui.text>{{ __('The fixtures are generated when the season is approved.') }}</x-ui.text>
            <div class="flex flex-wrap gap-2">
                <x-ui.btn :href="route('dashboard.seasons')" wire:navigate>{{ __('Go to season setup') }}</x-ui.btn>
                @if ($this->canGenerate)
                    @can(\App\Enums\Permission::SeasonEdit->value)
                        <x-ui.btn variant="primary" icon="bolt" wire:click="generateMissing">{{ __('Generate missing competitions') }}</x-ui.btn>
                    @endcan
                @endif
            </div>
        </x-ui.card>
    @elseif (mb_strlen(trim($team)) >= 2)
        {{-- ============ Wyniki wyszukiwania zespołu ============ --}}
        <x-ui.card class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <x-ui.heading>{{ __('Matches of teams matching „:search”', ['search' => trim($team)]) }}</x-ui.heading>
                <x-ui.btn size="sm" variant="ghost" icon="x-mark" wire:click="$set('team', '')">{{ __('Clear') }}</x-ui.btn>
            </div>
            @forelse ($this->teamFixtures->groupBy('competition_id') as $group)
                <div class="space-y-1.5" wire:key="tf-{{ $group->first()->competition_id }}">
                    <div class="text-xs font-bold uppercase tracking-wider text-ui-muted">{{ $group->first()->competition?->name }}</div>
                    @foreach ($group as $fixture)
                        <div class="grid grid-cols-[3.5rem_minmax(0,1fr)_3.5rem_minmax(0,1fr)] items-center gap-2 rounded-xl bg-ui-raised/60 px-3 py-2 text-sm" wire:key="tfx-{{ $fixture->id }}">
                            <span class="text-xs text-ui-muted">{{ __('Round :number', ['number' => $fixture->round]) }}</span>
                            <span class="truncate text-end">{{ $side($fixture->home, $fixture->home_seat) }}</span>
                            <span class="{{ $fixture->isPlayed() ? 'bg-(--club-deep) text-white' : 'bg-ui-line/60 text-ui-muted' }} rounded-md py-0.5 text-center text-xs font-bold tabular-nums">{{ $fixture->score() }}</span>
                            <span class="truncate">{{ $side($fixture->away, $fixture->away_seat) }}</span>
                        </div>
                    @endforeach
                </div>
            @empty
                <x-ui.text>{{ __('No team in this season matches the search.') }}</x-ui.text>
            @endforelse
            @if ($this->teamFixtures->count() >= 40)
                <x-ui.text class="text-xs">{{ __('Showing the first 40 matches. Type more of the name to narrow it down.') }}</x-ui.text>
            @endif
        </x-ui.card>
    @else
        {{-- ============ Statystyki wybranych rozgrywek ============ --}}
        @php
            $cs = $this->competitionStats;
            $decided = max(1, $cs['played']);
        @endphp
        {{-- Telefon (24.12.2026): cztery kafelki w dwóch kolumnach zamiast czterech pełnych ekranów jeden pod drugim. --}}
        <div class="grid grid-cols-2 gap-3 xl:grid-cols-4 max-sm:[&>section]:p-3">
            <x-ui.card class="space-y-2">
                <x-ui.text size="sm">{{ __('Played matches') }}</x-ui.text>
                <div class="font-display text-3xl font-bold tabular-nums">{{ $cs['played'] }}<span class="text-base text-ui-muted"> / {{ $cs['total'] }}</span></div>
                <div class="h-1.5 overflow-hidden rounded-full bg-ui-line"><i class="block h-full rounded-full bg-club" style="width: {{ $cs['total'] ? round($cs['played'] * 100 / $cs['total']) : 0 }}%"></i></div>
            </x-ui.card>
            <x-ui.card class="space-y-2">
                <x-ui.text size="sm">{{ __('Home · draw · away') }}</x-ui.text>
                <div class="flex h-3 overflow-hidden rounded-full bg-ui-line" aria-hidden="true">
                    <i class="bg-club" style="width: {{ $cs['home'] * 100 / $decided }}%"></i>
                    <i class="bg-zinc-400" style="width: {{ $cs['draw'] * 100 / $decided }}%"></i>
                    <i class="bg-(--club-accent)" style="width: {{ $cs['away'] * 100 / $decided }}%"></i>
                </div>
                <div class="flex justify-between text-xs font-semibold tabular-nums">
                    <span class="text-club">{{ $cs['home'] }}</span><span class="text-ui-muted">{{ $cs['draw'] }}</span><span class="text-amber-600 dark:text-amber-400">{{ $cs['away'] }}</span>
                </div>
            </x-ui.card>
            <x-ui.card class="space-y-1">
                <x-ui.text size="sm">{{ __('Biggest win') }}</x-ui.text>
                @if ($fixture = $cs['biggest'])
                    <div class="font-display text-2xl font-bold tabular-nums">{{ $fixture->score() }}</div>
                    <div class="truncate text-xs text-ui-muted">{{ $side($fixture->home, $fixture->home_seat) }} – {{ $side($fixture->away, $fixture->away_seat) }}</div>
                @else
                    <div class="font-display text-2xl font-bold text-ui-muted">—</div>
                @endif
            </x-ui.card>
            <x-ui.card class="space-y-1">
                <x-ui.text size="sm">{{ __('Goals per match') }}</x-ui.text>
                <div class="font-display text-2xl font-bold tabular-nums">{{ $cs['played'] ? number_format($cs['goals'] / $cs['played'], 2, ',', '') : '—' }}</div>
                @if ($fixture = $cs['wildest'])
                    <div class="truncate text-xs text-ui-muted">{{ __('Most goals') }}: {{ $fixture->score() }} · {{ $side($fixture->home, $fixture->home_seat) }} – {{ $side($fixture->away, $fixture->away_seat) }}</div>
                @endif
            </x-ui.card>
        </div>

        @if ($this->canGenerate)
            @can(\App\Enums\Permission::SeasonEdit->value)
                <div class="-mt-2 flex justify-end">
                    <x-ui.btn size="sm" variant="ghost" icon="bolt" wire:click="generateMissing">{{ __('Generate missing competitions') }}</x-ui.btn>
                </div>
            @endcan
        @endif

        {{-- ============ Ligi i rozgrywki 10-zespołowe: tabela i plansza kolejek ============ --}}
        @if ($this->isBoard)
            <div class="grid gap-6 xl:grid-cols-[19rem_1fr]">
                <x-ui.card class="space-y-3 self-start xl:sticky xl:top-4">
                    <x-ui.heading>{{ $this->competition->name }}</x-ui.heading>
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-[11px] uppercase tracking-wider text-ui-muted">
                                <th class="w-7 pb-1 text-start font-semibold">#</th>
                                <th class="pb-1 text-start font-semibold">{{ __('Team') }}</th>
                                <th class="w-8 pb-1 text-end font-semibold" title="{{ __('Played matches') }}">{{ __('P') }}</th>
                                <th class="w-10 pb-1 text-end font-semibold">{{ __('Pts') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($this->table as $row)
                                <tr class="border-t border-ui-line/60" wire:key="tb-{{ $row['entry_id'] }}">
                                    <td class="py-1.5">
                                        <span class="{{ $loop->first && $row['played'] > 0 ? 'bg-(--club-accent) text-(--club-deep)' : 'bg-ui-raised text-ui-muted' }} grid size-6 place-items-center rounded-md text-xs font-bold tabular-nums">{{ $loop->iteration }}</span>
                                    </td>
                                    <td class="max-w-0 py-1.5">
                                        <span class="block truncate {{ $row['team']?->is_bot ? 'text-ui-muted' : 'font-medium' }}">{{ $row['team']?->name }}</span>
                                    </td>
                                    <td class="py-1.5 text-end tabular-nums text-ui-muted">{{ $row['played'] }}</td>
                                    <td class="py-1.5 text-end font-bold tabular-nums">{{ $row['points'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <x-ui.text class="text-xs">{{ __('The team higher on the list is the favourite and plays at home.') }}</x-ui.text>
                </x-ui.card>

                <div class="grid gap-4 md:grid-cols-2 2xl:grid-cols-3">
                    @forelse ($this->rounds as $number => $fixtures)
                        @php
                            $matchday = $this->matchdays->get($number);
                            $playedHere = $fixtures->filter->isPlayed()->count();
                            $isNext = $number === $this->nextRound;
                        @endphp
                        <x-ui.card @class(['space-y-3', 'ring-2 ring-club' => $isNext]) wire:key="round-{{ $number }}">
                            <div class="flex items-start gap-3">
                                <span class="{{ $playedHere === $fixtures->count() ? 'bg-(--club-deep) text-white' : ($isNext ? 'bg-club text-club-ink' : 'bg-ui-raised text-ui-muted') }} grid size-10 shrink-0 place-items-center rounded-xl font-display text-lg font-bold tabular-nums">{{ $number }}</span>
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center gap-2">
                                        <x-ui.heading>{{ __('Round :number', ['number' => $number]) }}</x-ui.heading>
                                        @if ($isNext)
                                            <span class="rounded-md bg-(--club-accent) px-1.5 py-0.5 text-[11px] font-bold uppercase text-(--club-deep)">{{ __('Up next') }}</span>
                                        @endif
                                    </div>
                                    <div class="truncate text-xs text-ui-muted">
                                        @if ($matchday && filled($matchday->opponent))
                                            {{ $matchday->fixture }}@if ($matchday->kickoff_at) · {{ $matchday->kickoff_at->translatedFormat('j M, H:i') }}@endif
                                        @else
                                            {{ __('Lech match not set yet') }}
                                        @endif
                                    </div>
                                </div>
                            </div>
                            <ul class="space-y-1">
                                @foreach ($fixtures as $fixture)
                                    @php
                                        $homeWin = $fixture->isPlayed() && $fixture->home_goals > $fixture->away_goals;
                                        $awayWin = $fixture->isPlayed() && $fixture->away_goals > $fixture->home_goals;
                                    @endphp
                                    <li class="grid grid-cols-[minmax(0,1fr)_3rem_minmax(0,1fr)] items-center gap-2 rounded-lg px-1 py-1 text-sm hover:bg-ui-raised/60">
                                        <span @class(['truncate text-end', 'font-bold' => $homeWin, 'text-ui-muted' => $awayWin])>{{ $fixture->home->seasonTeam->name }}</span>
                                        <span class="{{ $fixture->isPlayed() ? 'bg-(--club-deep) text-white' : 'bg-ui-raised text-ui-muted' }} rounded-md py-0.5 text-center text-xs font-bold tabular-nums">{{ $fixture->score() }}</span>
                                        <span @class(['truncate', 'font-bold' => $awayWin, 'text-ui-muted' => $homeWin])>{{ $fixture->away->seasonTeam->name }}</span>
                                    </li>
                                @endforeach
                            </ul>
                            <div class="h-1 overflow-hidden rounded-full bg-ui-line" title="{{ $playedHere }} / {{ $fixtures->count() }}">
                                <i class="block h-full bg-club" style="width: {{ $fixtures->count() ? round($playedHere * 100 / $fixtures->count()) : 0 }}%"></i>
                            </div>
                        </x-ui.card>
                    @empty
                        <x-ui.card class="md:col-span-2 2xl:col-span-3">
                            <x-ui.heading>{{ __('No matches yet.') }}</x-ui.heading>
                            <x-ui.text class="mt-1">{{ __('This competition has no fixtures generated yet. Add exactly 10 teams and generate them on the Competitions page.') }}</x-ui.text>
                        </x-ui.card>
                    @endforelse
                </div>
            </div>

        {{-- ============ Puchar Polski, Liga podwórkowa, puchary europejskie: lista meczów rundy ============ --}}
        @elseif ($this->isRoundList)
            @php
                $isCup = $this->competition->type === \App\Enums\CompetitionType::Cup;
                $isSwiss = $this->competition->type === \App\Enums\CompetitionType::Swiss;
                $matches = $this->roundFixtures;
            @endphp

            {{-- Rundy jako przyciski w jednym rzędzie (na telefonie przewijane w bok) --}}
            <nav class="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1" aria-label="{{ __('Round') }}">
                @foreach (range(1, \App\Support\CupBracket::ROUNDS) as $number)
                    <button type="button" wire:click="$set('round', {{ $number }})" wire:key="rd-{{ $number }}"
                        @if ($round === $number) aria-current="true" @endif
                        class="{{ $round === $number ? 'bg-(--club-deep) text-white shadow' : 'bg-ui-raised text-ui-muted hover:text-ui-ink' }} flex shrink-0 flex-col items-start rounded-xl px-3 py-2 text-start transition">
                        <span class="font-display text-lg font-bold leading-none tabular-nums">{{ $number }}</span>
                        <span class="mt-0.5 max-w-32 truncate text-[11px] font-semibold">{{ $isSwiss ? __('Round :number', ['number' => $number]) : $this->competition->type->stageLabel($number) }}</span>
                    </button>
                @endforeach
            </nav>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.filter-pills model="state" :value="$state" :options="['' => __('All'), 'played' => __('Played matches'), 'open' => __('To play')]" />
                    <x-ui.text size="sm">
                        {{ trans_choice(':count team|:count teams', $this->entryCount) }}
                        @if ($isCup) · {{ \App\Support\CupBracket::seatsInRound($round) }} {{ __('teams') }} {{ __('in this round') }}@endif
                    </x-ui.text>
                </div>
                @if ($isSwiss)
                    @can(\App\Enums\Permission::SeasonEdit->value)
                        @if ($this->drawnRounds < \App\Actions\Competitions\DrawSwissRound::ROUNDS)
                            <x-ui.btn variant="primary" icon="arrows-right-left" wire:click="drawRound">{{ __('Draw round :number', ['number' => $this->drawnRounds + 1]) }}</x-ui.btn>
                        @endif
                    @endcan
                @endif
            </div>

            <x-ui.callout icon="information-circle" class="text-sm">
                @if ($isCup)
                    {{ __('The bracket is fixed: the best seat plays the worst. The winner takes the better seat of the pair, so later rounds show seat numbers until the results decide who stands there.') }}
                @elseif (!$isSwiss)
                    {{ __('Four groups of six teams, everyone plays everyone once. Points and tie-breakers as in the leagues.') }}
                    {{ __('The round of 16 is drawn after the last group matchday.') }}
                @else
                    {{ __('Round 1 is drawn from the pre-season list (1-2, 3-4, ...). Next rounds follow the standings after the previous round has results. With an odd number of teams the last team in the standings plays a virtual opponent (Lech Poznań).') }}
                @endif
            </x-ui.callout>

            <div class="grid gap-2 lg:grid-cols-2">
                @forelse ($matches as $fixture)
                    @php
                        $homeWin = $fixture->isPlayed() && ($fixture->home_goals > $fixture->away_goals || ($fixture->winner_entry_id && $fixture->winner_entry_id === $fixture->home_entry_id));
                        $awayWin = $fixture->isPlayed() && !$homeWin && ($fixture->away_goals > $fixture->home_goals || ($fixture->winner_entry_id && $fixture->winner_entry_id === $fixture->away_entry_id));
                    @endphp
                    <div class="grid grid-cols-[2.75rem_minmax(0,1fr)_3.25rem_minmax(0,1fr)] items-center gap-2 rounded-xl border border-ui-line bg-ui-surface px-3 py-2.5 text-sm" wire:key="fx-{{ $fixture->id }}">
                        <span class="text-[11px] tabular-nums text-ui-muted">{{ $fixture->home_seat }}–{{ $fixture->away_seat ?? '—' }}</span>
                        <span @class(['truncate text-end', 'font-bold' => $homeWin, 'text-ui-muted' => $awayWin || !$fixture->home])>{{ $side($fixture->home, $fixture->home_seat) }}</span>
                        <span class="{{ $fixture->isPlayed() ? 'bg-(--club-deep) text-white' : 'bg-ui-raised text-ui-muted' }} rounded-md py-0.5 text-center text-xs font-bold tabular-nums">{{ $fixture->score() }}</span>
                        <span @class(['truncate', 'font-bold' => $awayWin, 'text-ui-muted' => $homeWin || !$fixture->away, 'italic' => $fixture->isBye()])>{{ $side($fixture->away, $fixture->away_seat) }}</span>
                    </div>
                @empty
                    <x-ui.card class="lg:col-span-2 py-10 text-center">
                        <x-ui.text>{{ $isSwiss && $state === '' ? __('This round has not been drawn yet.') : __('No matches in this round.') }}</x-ui.text>
                    </x-ui.card>
                @endforelse
            </div>
            {{ $matches?->links() }}

        {{-- ============ Rozgrywki ręczne bez stałego terminarza (Liga Legend) ============ --}}
        @else
            <x-ui.card class="space-y-3">
                <x-ui.heading>{{ $this->competition->name }}</x-ui.heading>
                <x-ui.text>{{ __('The fixtures of this competition are not generated automatically yet. The participants are managed on the Competitions page.') }}</x-ui.text>
                <ol class="grid gap-1 sm:grid-cols-2">
                    @foreach ($this->entries as $entry)
                        <li class="flex items-center gap-2 rounded-lg bg-ui-raised/60 px-2 py-1.5 text-sm">
                            <span class="w-6 text-right tabular-nums text-ui-muted">{{ $entry->seed }}.</span>
                            <span class="truncate">{{ $entry->seasonTeam->name }}</span>
                        </li>
                    @endforeach
                </ol>
            </x-ui.card>
        @endif
    @endif
</div>
