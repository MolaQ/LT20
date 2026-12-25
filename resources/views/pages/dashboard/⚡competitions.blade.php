<?php

use App\Actions\Competitions\BuildCompetitions;
use App\Enums\CompetitionType;
use App\Enums\Permission;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Support\Audit;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Rozgrywki tworzone ręcznie (regulamin, punkty 7 i 10): Liga Mistrzów, Liga Europy, Liga Konferencji,
 * i Liga Legend. Ich skład zależy od wyników poprzedniego sezonu i punktów
 * Hall of Fame, więc admin sam wybiera uczestników z listy zespołów sezonu.
 * Gdy jest podstawa, rozgrywki można utworzyć albo uzupełnić automatycznie: ligi europejskie z tabel końcowych
 * poprzedniego sezonu, Złotą Ligę z wpłat (przyciski „Utwórz z historii” i „Uzupełnij z …”).
 * Puchary europejskie (24 zespoły) dostają fazę grupową
 * z EuropeanCup; miejsca ustawiają się według pozycji zespołów na liście przedsezonowej (wyżej = faworyt = gospodarz).
 * Podgląd: season-list. Zmiany: season-edit.
 * Nowy wygląd (2.12.2026): baner z liczbami, rozgrywki jako karty w barwach rozgrywek (CompetitionColors)
 * z paskiem zapełnienia, uczestnicy jako siatka z rozstawieniem.
 */
new class extends Component {
    #[Url(as: 'season', except: 0)]
    public int $seasonId = 0;

    // Wybrane rozgrywki (id) do edycji uczestników.
    #[Url(as: 'c', except: 0)]
    public int $selectedId = 0;

    // Nowe rozgrywki.
    public string $newType = '';

    // Wyszukiwarka zespołów do dodania.
    public string $search = '';

    // Usuwanie rozgrywek.
    public ?int $deleteId = null;
    public string $deleteName = '';

    public function mount(): void
    {
        if (!Season::whereKey($this->seasonId)->exists()) {
            $this->seasonId = Season::current()?->id ?? (int) Season::orderByDesc('number')->value('id');
        }
    }

    public function render(): View
    {
        return $this->view()->title(__('Competitions'));
    }

    public function updatedSeasonId(): void
    {
        $this->reset('selectedId', 'search');
    }

    public function updatedSelectedId(): void
    {
        $this->reset('search');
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

    /** Czy w tym sezonie można jeszcze zmieniać rozgrywki (wszystko poza zakończonym). */
    #[Computed]
    public function isOpen(): bool
    {
        return $this->season !== null && $this->season->status !== SeasonStatus::Finished;
    }

    /** Rozgrywki ręczne sezonu. */
    #[Computed]
    public function competitions()
    {
        return Competition::where('season_id', $this->seasonId)
            ->whereIn('type', array_map(fn($t) => $t->value, CompetitionType::manual()))
            ->withCount(['entries', 'fixtures'])
            ->orderBy('id')
            ->get();
    }

    /** Typy rozgrywek, których sezon jeszcze nie ma (po jednym na sezon). */
    #[Computed]
    public function availableTypes(): array
    {
        $existing = $this->competitions->map(fn($c) => $c->type)->all();

        return array_values(array_filter(CompetitionType::manual(), fn($t) => !in_array($t, $existing, true)));
    }

    #[Computed]
    public function selected(): ?Competition
    {
        return $this->competitions->firstWhere('id', $this->selectedId) ?? $this->competitions->first();
    }

    /** Uczestnicy wybranych rozgrywek według rozstawienia. */
    #[Computed]
    public function entries()
    {
        if (!$this->selected) {
            return collect();
        }

        return $this->selected
            ->entries()
            ->with(['seasonTeam.user:id,name,team_name', 'seasonTeam.bot:id,name'])
            ->get();
    }

    /** Zespoły z listy sezonu pasujące do wyszukiwania i jeszcze nie dodane do tych rozgrywek. */
    #[Computed]
    public function results()
    {
        $term = trim($this->search);

        if (!$this->selected || mb_strlen($term) < 2) {
            return collect();
        }

        $like = '%' . $term . '%';

        return SeasonTeam::query()
            ->with(['user:id,name,team_name', 'bot:id,name'])
            ->where('season_id', $this->seasonId)
            ->whereNotIn('id', CompetitionEntry::where('competition_id', $this->selected->id)->select('season_team_id'))
            ->where(function ($q) use ($like) {
                $q->whereHas('user', fn($u) => $u->where('team_name', 'like', $like)->orWhere('name', 'like', $like))->orWhereHas('bot', fn($b) => $b->where('name', 'like', $like));
            })
            ->orderBy('position')
            ->limit(10)
            ->get();
    }

    /**
     * Proponowane zespoły do wybranych rozgrywek (do 20), żeby nie szukać ich ręcznie:
     *  - najpierw skład z historii (ligi europejskie: miejsca 1/2/3 lig z poprzedniego sezonu),
     *  - potem czołówka listy przedsezonowej (Liga Legend: tylko zespoły ludzi).
     * W ligach europejskich zespół może grać tylko w jednej z nich, więc znika z propozycji wszystkich trzech.
     *
     * @return \Illuminate\Support\Collection<int, array{team: SeasonTeam, history: bool}>
     */
    #[Computed]
    public function suggestions()
    {
        $competition = $this->selected;

        if (!$competition || !$this->isOpen || ($competition->type->size() !== null && $competition->entries_count >= $competition->type->size())) {
            return collect();
        }

        $european = [CompetitionType::Champions->value, CompetitionType::Europa->value, CompetitionType::Conference->value];
        $blocking = in_array($competition->type->value, $european, true)
            ? Competition::where('season_id', $this->seasonId)->whereIn('type', $european)->pluck('id')
            : collect([$competition->id]);
        $taken = CompetitionEntry::whereIn('competition_id', $blocking)->pluck('season_team_id')->all();

        $history = $competition->type === CompetitionType::Legends
            ? []
            : array_values(app(BuildCompetitions::class)->historySeats($this->season, $competition->type));

        $history = array_values(array_diff($history, $taken));
        $limit = max(20, (int) $competition->type->size());

        $rest = SeasonTeam::where('season_id', $this->seasonId)
            ->whereNotIn('id', array_merge($taken, $history))
            ->when($competition->type === CompetitionType::Legends, fn($q) => $q->whereNotNull('user_id'))
            ->orderBy('position')
            ->limit(max(0, $limit - count($history)))
            ->pluck('id')
            ->all();

        $ids = array_slice(array_merge($history, $rest), 0, $limit);
        $teams = SeasonTeam::with(['user:id,name,team_name', 'bot:id,name'])->whereIn('id', $ids)->get()->keyBy('id');

        return collect($ids)
            ->filter(fn($id) => $teams->has($id))
            ->map(fn($id) => ['team' => $teams[$id], 'history' => in_array($id, $history, true)])
            ->values();
    }

    /** Dodaje propozycje po kolei, aż rozgrywki będą miały komplet (ligi 10-zespołowe) albo skończy się lista. */
    public function addSuggestions(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if (!$this->ensureOpen() || !$this->ensureNoFixtures()) {
            return;
        }

        $competition = $this->selected;
        $free = $competition->type->size() !== null ? $competition->type->size() - $competition->entries_count : $this->suggestions->count();
        $added = [];

        foreach ($this->suggestions->take(max(0, $free)) as $row) {
            CompetitionEntry::firstOrCreate(
                ['competition_id' => $competition->id, 'season_team_id' => $row['team']->id],
                ['seed' => ((int) CompetitionEntry::where('competition_id', $competition->id)->max('seed')) + 1],
            );
            $added[] = $row['team']->name;
        }

        if ($added !== []) {
            Audit::log('competition.updated', null, [], ['added' => implode(', ', $added)], $competition->name . ' (' . $this->season->title . ')');
        }

        $this->clearCaches();
        $this->dispatch('ui-toast', text: __('Teams added: :count.', ['count' => count($added)]), variant: 'success');
    }

    /** Poprzedni zakończony sezon: podstawa do automatycznych składów lig europejskich. */
    #[Computed]
    public function previousSeason(): ?Season
    {
        return $this->season ? app(BuildCompetitions::class)->previousSeason($this->season) : null;
    }

    /** Rozgrywki, których sezon nie ma, a które mają skład w historii (ligi europejskie). */
    #[Computed]
    public function missingFromHistory(): array
    {
        if (!$this->season) {
            return [];
        }

        $build = app(BuildCompetitions::class);

        return array_values(array_filter($this->availableTypes, fn(CompetitionType $type) => $build->historySeats($this->season, $type) !== []));
    }

    /** Czy wybrane (puste) rozgrywki mają skład w historii. */
    #[Computed]
    public function selectedHasHistory(): bool
    {
        return $this->selected !== null && app(BuildCompetitions::class)->historySeats($this->season, $this->selected->type) !== [];
    }

    /** Opis składu danego typu (wg regulaminu). */
    public function hint(CompetitionType $type): string
    {
        return match ($type) {
            CompetitionType::Champions, CompetitionType::Europa, CompetitionType::Conference => __('24 teams: 4 groups of 6 (matchdays 1-5, round robin), the top 4 of each group play the round of 16, quarter-finals, semi-finals and the final (matchdays 6-9).'),
            CompetitionType::Legends => __('Human teams only. Every matchday each team plays two duels (1-2, 2-3 … and 1-N, by the table), two losses in one matchday knock it out.'),
            default => '',
        };
    }

    /* ==================================================================
     | ROZGRYWKI
     * ================================================================*/

    public function openCreate(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if (!$this->ensureOpen()) {
            return;
        }

        $this->newType = $this->availableTypes[0]->value ?? '';

        $this->dispatch('ui-sheet', name: 'competition-form');
    }

    public function create(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if (!$this->ensureOpen()) {
            return;
        }

        $type = CompetitionType::tryFrom($this->newType);
        abort_if($type === null || !$type->isManual(), 422);

        if (Competition::where('season_id', $this->seasonId)->where('type', $type->value)->exists()) {
            $this->addError('newType', __('This competition already exists in the season.'));

            return;
        }

        $competition = Competition::create([
            'season_id' => $this->seasonId,
            'type' => $type,
            'tier' => null,
            'name' => $type->label(),
        ]);

        Audit::log('competition.created', null, [], ['name' => $competition->name], $competition->name . ' (' . $this->season->title . ')');

        $this->selectedId = $competition->id;
        $this->reset('newType');
        $this->clearCaches();

        $this->dispatch('ui-sheet', name: 'competition-form', open: false);
        $this->dispatch('ui-toast', text: __('Competition created.'), variant: 'success');
    }

    /** Tworzy brakujące ligi europejskie (z tabel końcowych poprzedniego sezonu) i Złotą Ligę (z wpłat), regulamin, punkt 10. */
    public function createFromHistory(BuildCompetitions $build): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if (!$this->ensureOpen()) {
            return;
        }

        $created = $build->buildFromHistory($this->season);

        if ($created === 0) {
            $this->dispatch('ui-toast', text: __('There is nothing to create from history.'), variant: 'warning');

            return;
        }

        Audit::log('competition.created', null, [], ['from_history' => true, 'count' => $created], $this->season->title);

        $this->reset('selectedId');
        $this->clearCaches();
        $this->dispatch('ui-toast', text: __('Created from history: :count.', ['count' => $created]), variant: 'success');
    }

    /** Uzupełnia puste rozgrywki składem z historii (ligi europejskie: poprzedni sezon). */
    public function fillFromHistory(BuildCompetitions $build): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if (!$this->ensureOpen()) {
            return;
        }

        $competition = $this->selected;
        abort_if($competition === null, 422);

        $added = $build->fillFromHistory($competition);

        if ($added === 0) {
            $this->dispatch('ui-toast', text: __('There is nothing to add from history.'), variant: 'warning');

            return;
        }

        Audit::log('competition.updated', null, [], ['from_history' => true, 'teams' => $added], $competition->name . ' (' . $this->season->title . ')');

        $this->clearCaches();
        $this->dispatch('ui-toast', text: __('Teams added from history: :count.', ['count' => $added]), variant: 'success');
    }

    public function confirmDelete(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if (!$this->ensureOpen()) {
            return;
        }

        $competition = $this->findCompetition($id);

        $this->deleteId = $competition->id;
        $this->deleteName = $competition->name;

        $this->dispatch('ui-sheet', name: 'delete-competition');
    }

    public function delete(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if (!$this->ensureOpen()) {
            return;
        }

        $competition = $this->findCompetition((int) $this->deleteId);

        DB::transaction(function () use ($competition): void {
            $competition->fixtures()->delete();
            $competition->entries()->delete();
            $competition->delete();
        });

        Audit::log('competition.deleted', null, ['name' => $competition->name], [], $competition->name . ' (' . $this->season->title . ')');

        $this->dispatch('ui-sheet', name: 'delete-competition', open: false);
        $this->reset('deleteId', 'deleteName', 'selectedId');
        $this->clearCaches();
        $this->dispatch('ui-toast', text: __('Competition deleted.'), variant: 'success');
    }

    /* ==================================================================
     | UCZESTNICY
     * ================================================================*/

    public function addTeam(int $seasonTeamId): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if (!$this->ensureOpen() || !$this->ensureNoFixtures()) {
            return;
        }

        $competition = $this->selected;
        $team = SeasonTeam::where('season_id', $this->seasonId)->findOrFail($seasonTeamId);

        if ($competition->type->size() !== null && $competition->entries_count >= $competition->type->size()) {
            $this->dispatch('ui-toast', text: __('This competition already has :teams.', ['teams' => trans_choice(':count team|:count teams', $competition->type->size())]), variant: 'warning');

            return;
        }

        if (CompetitionEntry::where('competition_id', $competition->id)->where('season_team_id', $team->id)->exists()) {
            return;
        }

        // Zespół gra najwyżej w jednej lidze europejskiej sezonu.
        $european = [CompetitionType::Champions->value, CompetitionType::Europa->value, CompetitionType::Conference->value];
        if (in_array($competition->type->value, $european, true)) {
            $other = CompetitionEntry::where('season_team_id', $team->id)
                ->whereIn('competition_id', Competition::where('season_id', $this->seasonId)->whereIn('type', $european)->select('id'))
                ->with('competition:id,name')
                ->first();

            if ($other) {
                $this->dispatch('ui-toast', text: __(':team already plays in :competition.', ['team' => $team->name, 'competition' => $other->competition->name]), variant: 'warning');

                return;
            }
        }

        CompetitionEntry::create([
            'competition_id' => $competition->id,
            'season_team_id' => $team->id,
            'seed' => ((int) CompetitionEntry::where('competition_id', $competition->id)->max('seed')) + 1,
        ]);

        Audit::log('competition.updated', null, [], ['added' => $team->name], $competition->name . ' (' . $this->season->title . ')');

        $this->reset('search');
        $this->clearCaches();
    }

    public function removeTeam(int $entryId): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if (!$this->ensureOpen() || !$this->ensureNoFixtures()) {
            return;
        }

        $competition = $this->selected;
        $entry = CompetitionEntry::with('seasonTeam')->where('competition_id', $competition->id)->findOrFail($entryId);
        $name = $entry->seasonTeam->name;

        $entry->delete();

        Audit::log('competition.updated', null, ['removed' => $name], [], $competition->name . ' (' . $this->season->title . ')');

        $this->clearCaches();
    }

    /* ==================================================================
     | TERMINARZ (tylko ligi 10-zespołowe)
     * ================================================================*/

    /**
     * Ustawia miejsca według pozycji na liście przedsezonowej (wyżej na liście = niższy numer,
     * czyli faworyt i gospodarz) i generuje terminarz: 9 kolejek z LeagueSchedule albo fazę grupową
     * pucharów europejskich (rozstawienie 1-4 = pierwsze zespoły grup A-D, 5-8 drugie itd.).
     */
    public function generateFixtures(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if (!$this->ensureOpen()) {
            return;
        }

        $competition = $this->selected;
        abort_unless($competition?->type->size() !== null, 422);

        if ($competition->fixtures_count > 0) {
            $this->dispatch('ui-toast', text: __('The fixtures are already generated. Clear them first.'), variant: 'warning');

            return;
        }

        $entries = $competition->entries()->with('seasonTeam:id,position')->get();

        if ($entries->count() !== $competition->type->size()) {
            $this->dispatch('ui-toast', text: __('Exactly :count teams are needed to generate the fixtures.', ['count' => $competition->type->size()]), variant: 'warning');

            return;
        }

        $matches = DB::transaction(function () use ($competition, $entries): int {
            // Dwa kroki, żeby nie złamać unikalności (competition_id, seed).
            CompetitionEntry::where('competition_id', $competition->id)->increment('seed', 1000);

            $ordered = $entries->sortBy(fn($e) => $e->seasonTeam->position)->values();
            $entryBySeed = [];

            foreach ($ordered as $index => $entry) {
                $seed = $index + 1;
                $entry->update(['seed' => $seed]);
                $entryBySeed[$seed] = $entry->id;
            }

            return app(BuildCompetitions::class)->createSchedule($competition, $entryBySeed);
        });

        Audit::log('competition.drawn', null, [], ['matches' => $matches], $competition->name . ' (' . $this->season->title . ')');

        $this->clearCaches();
        $this->dispatch('ui-toast', text: __('Fixtures generated.'), variant: 'success');
    }

    /** Usuwa terminarz, żeby można było znów zmieniać uczestników. */
    public function clearFixtures(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if (!$this->ensureOpen()) {
            return;
        }

        $competition = $this->selected;
        abort_if($competition === null, 422);

        $competition->fixtures()->delete();

        Audit::log('competition.updated', null, ['fixtures' => 'cleared'], [], $competition->name . ' (' . $this->season->title . ')');

        $this->clearCaches();
        $this->dispatch('ui-toast', text: __('Fixtures cleared.'), variant: 'success');
    }

    /* ==================================================================
     | POMOCNICZE
     * ================================================================*/

    private function findCompetition(int $id): Competition
    {
        return Competition::where('season_id', $this->seasonId)
            ->whereIn('type', array_map(fn($t) => $t->value, CompetitionType::manual()))
            ->findOrFail($id);
    }

    private function ensureOpen(): bool
    {
        if (!$this->isOpen) {
            $this->dispatch('ui-toast', text: __('The season is finished, the competitions cannot be changed.'), variant: 'warning');

            return false;
        }

        return true;
    }

    /** Skład zmienia się tylko, gdy terminarz nie jest wygenerowany (inaczej mecze wskazywałyby na nieistniejących uczestników). */
    private function ensureNoFixtures(): bool
    {
        abort_if($this->selected === null, 422);

        if ($this->selected->fixtures_count > 0) {
            $this->dispatch('ui-toast', text: __('Clear the fixtures before changing the participants.'), variant: 'warning');

            return false;
        }

        return true;
    }

    private function clearCaches(): void
    {
        unset($this->competitions, $this->availableTypes, $this->missingFromHistory, $this->selectedHasHistory, $this->selected, $this->entries, $this->results, $this->suggestions);
        // Zapamiętane tabele na stronach gry (Standings w PageCache) do policzenia od nowa po zmianie składu rozgrywek.
        \App\Support\PageCache::flush();
    }

    private function authorizeAbility(Permission $permission): void
    {
        abort_unless(auth()->user()?->can($permission->value), 403);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">

    @php
        $manual = $this->competitions;
        $teamsIn = $manual->sum('entries_count');
        $full = $manual->filter(fn ($c) => $c->type->size() === null ? $c->entries_count > 0 : $c->entries_count >= $c->type->size())->count();
    @endphp
    <x-admin-hero :title="__('Competitions')" icon="trophy"
        :subtitle="__('All competitions, including Liga Legend and the European cups, are created when the season is approved.')"
        :eyebrow="$this->season ? $this->season->title . ' · ' . $this->season->status->label() : null">
        @if ($this->season)
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <x-admin-hero-stat :label="__('Competitions created by hand')" :value="$manual->count()" />
                <x-admin-hero-stat :label="__('Full line-ups')" :value="$full . ' / ' . $manual->count()" :percent="$manual->count() ? $full * 100 / $manual->count() : 0" />
                <x-admin-hero-stat :label="__('Teams in them')" :value="$teamsIn" />
                <x-admin-hero-stat :label="__('With fixtures')" :value="$manual->where('fixtures_count', '>', 0)->count()" tone="good" />
            </div>
        @endif
        <div class="flex flex-wrap items-end gap-2">
            @if ($this->season && $this->isOpen && count($this->missingFromHistory) > 0)
                @can(\App\Enums\Permission::SeasonEdit->value)
                    <button type="button" wire:click="createFromHistory"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-white/10 px-3 py-2 text-sm font-semibold ring-1 ring-white/15 transition hover:bg-white/20">
                        <x-ui.icon name="sparkles" variant="mini" class="size-4" />{{ __('Create from history') }} ({{ count($this->missingFromHistory) }})
                    </button>
                @endcan
            @endif
            @if ($this->season && $this->isOpen && count($this->availableTypes) > 0)
                @can(\App\Enums\Permission::SeasonEdit->value)
                    <button type="button" wire:click="openCreate"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-(--club-accent) px-3 py-2 text-sm font-bold text-(--club-deep) transition hover:brightness-105">
                        <x-ui.icon name="plus" variant="mini" class="size-4" />{{ __('New competition') }}
                    </button>
                @endcan
            @endif
        </div>
    </x-admin-hero>

    @if ($this->seasons->count() > 1)
        <div class="w-full sm:w-64">
            <x-ui.select wire:model.live="seasonId" :label="__('Season')">
                @foreach ($this->seasons as $option)
                    <x-ui.select.option :value="$option->id">{{ $option->title }} ({{ $option->status->label() }})</x-ui.select.option>
                @endforeach
            </x-ui.select>
        </div>
    @endif

    <x-ui.callout icon="information-circle" variant="secondary">
        <p>
            {{ __('Liga Legend, the leagues, the cup and Liga podwórkowa are created automatically when the season is approved (or with "Generate missing competitions" on the Fixtures page), because they depend on the final season list.') }}
        </p>
    </x-ui.callout>

    @if (!$this->season)
        <x-ui.card class="space-y-4">
            <x-ui.heading>{{ __('Create a season first.') }}</x-ui.heading>
            <div>
                <x-ui.btn variant="primary" :href="route('dashboard.seasons')" wire:navigate>
                    {{ __('Go to season setup') }}
                </x-ui.btn>
            </div>
        </x-ui.card>
    @elseif ($this->competitions->isEmpty())
        <x-ui.card class="space-y-2">
            <x-ui.heading>{{ __('No competitions created by hand yet.') }}</x-ui.heading>
            <x-ui.text>
                {{ __('Their teams depend on the previous season, payments and Hall of Fame points, so you choose them yourself.') }}
            </x-ui.text>
        </x-ui.card>
    @else
        <div class="grid gap-6 xl:grid-cols-[18rem_1fr]">

            {{-- Lista rozgrywek: karty w barwach rozgrywek z paskiem zapełnienia --}}
            <div class="grid gap-2 self-start sm:grid-cols-2 xl:grid-cols-1">
                @foreach ($this->competitions as $competition)
                    @php
                        $size = $competition->type->size();
                        $on = $this->selected?->id === $competition->id;
                    @endphp
                    <button type="button" wire:click="$set('selectedId', {{ $competition->id }})" wire:key="comp-{{ $competition->id }}"
                        style="{{ \App\Support\CompetitionColors::style(\App\Support\CompetitionColors::keyOf($competition)) }}"
                        @class(['comp-banner w-full rounded-2xl p-3 text-start transition', 'ring-2 ring-offset-2 ring-(--club-accent) ring-offset-ui-bg' => $on, 'opacity-75 hover:opacity-100' => !$on])>
                        <span class="relative z-10 block font-display font-bold">{{ $competition->name }}</span>
                        <span class="relative z-10 block text-xs opacity-80">
                            {{ trans_choice(':count team|:count teams', $competition->entries_count) }}@if ($size) / {{ $size }}@endif
                            @if ($competition->fixtures_count > 0) · {{ trans_choice(':count match|:count matches', $competition->fixtures_count) }}@endif
                        </span>
                        @if ($size)
                            <span class="relative z-10 mt-2 block h-1.5 overflow-hidden rounded-full bg-black/20">
                                <i class="comp-accent block h-full rounded-full bg-current" style="width: {{ min(100, round($competition->entries_count * 100 / $size)) }}%"></i>
                            </span>
                        @endif
                    </button>
                @endforeach
            </div>

            {{-- Szczegóły wybranych rozgrywek --}}
            @if ($this->selected)
                @php
                    $selected = $this->selected;
                    $fixed = $selected->fixtures_count > 0;
                @endphp

                <x-ui.card class="space-y-5">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <x-ui.heading size="lg">{{ $selected->name }}</x-ui.heading>
                            <x-ui.text class="text-sm">{{ $this->hint($selected->type) }}</x-ui.text>
                        </div>

                        <div class="flex flex-wrap gap-2">
                            <x-ui.btn size="sm"
                                :href="route('dashboard.fixtures', ['season' => $this->seasonId, 'c' => 'c-'.$selected->id])"
                                wire:navigate>
                                {{ __('Open fixtures') }}
                            </x-ui.btn>

                            @if ($this->isOpen)
                                @can(\App\Enums\Permission::SeasonEdit->value)
                                    <x-ui.btn size="sm" variant="danger" icon="trash"
                                        wire:click="confirmDelete({{ $selected->id }})">
                                        {{ __('Delete') }}
                                    </x-ui.btn>
                                @endcan
                            @endif
                        </div>
                    </div>

                    {{-- Uczestnicy --}}
                    <div class="space-y-2">
                        <x-ui.heading>{{ __('Teams') }} ({{ $selected->entries_count }})</x-ui.heading>

                        @forelse ($this->entries as $entry)
                            <div class="flex items-center gap-3 rounded-xl bg-ui-raised/60 px-2.5 py-1.5 text-sm" wire:key="entry-{{ $entry->id }}">
                                <span class="grid size-7 shrink-0 place-items-center rounded-lg bg-ui-surface text-xs font-bold tabular-nums">{{ $entry->seed }}</span>
                                <span class="min-w-0 flex-1 truncate">{{ $entry->seasonTeam->name }}</span>
                                <span class="text-xs text-zinc-400">#{{ $entry->seasonTeam->position }}</span>
                                @if ($entry->seasonTeam->is_bot)
                                    <x-ui.badge size="sm" color="zinc">{{ __('Bot') }}</x-ui.badge>
                                @endif

                                @if ($this->isOpen && !$fixed)
                                    @can(\App\Enums\Permission::SeasonEdit->value)
                                        <x-ui.btn size="xs" variant="ghost" icon="x-mark"
                                            wire:click="removeTeam({{ $entry->id }})" wire:confirm="{{ __('Remove this team from the competition?') }}" :aria-label="__('Remove')" />
                                    @endcan
                                @endif
                            </div>
                        @empty
                            <x-ui.text class="text-sm">{{ __('No teams yet.') }}</x-ui.text>

                            @if ($this->isOpen && $this->selectedHasHistory)
                                @can(\App\Enums\Permission::SeasonEdit->value)
                                    <div>
                                        <x-ui.btn size="sm" icon="sparkles" wire:click="fillFromHistory">
                                            {{ __('Fill from :season', ['season' => $this->previousSeason?->title]) }}
                                        </x-ui.btn>
                                    </div>
                                @endcan
                            @endif
                        @endforelse
                    </div>

                    {{-- Dodawanie zespołów --}}
                    @if ($this->isOpen && !$fixed)
                        @can(\App\Enums\Permission::SeasonEdit->value)
                            <div class="space-y-2">
                                <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" clearable
                                    :label="__('Add a team')"
                                    :placeholder="__('Search the season list by team or player name...')" />

                                @foreach ($this->results as $team)
                                    <div class="flex items-center gap-3 text-sm" wire:key="result-{{ $team->id }}">
                                        <span class="min-w-0 flex-1 truncate">{{ $team->name }}</span>
                                        <span class="text-xs text-zinc-400">#{{ $team->position }} &middot;
                                            {{ $team->league->label() }}</span>
                                        <x-ui.btn size="xs" icon="plus"
                                            wire:click="addTeam({{ $team->id }})">{{ __('Add') }}</x-ui.btn>
                                    </div>
                                @endforeach
                            </div>

                            {{-- Propozycje: historia, potem czołówka listy (dodany zespół znika z listy) --}}
                            @if ($this->suggestions->isNotEmpty())
                                <div class="space-y-2 border-t border-ui-line pt-4 ">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <x-ui.heading size="sm">{{ __('Proposed teams') }}</x-ui.heading>
                                        <x-ui.btn size="xs" variant="primary" icon="sparkles" wire:click="addSuggestions">
                                            {{ $selected->type->size() !== null
                                                ? __('Add :count proposed', ['count' => min($selected->type->size() - $selected->entries_count, $this->suggestions->count())])
                                                : __('Add all proposed') }}
                                        </x-ui.btn>
                                    </div>
                                    @if (in_array($selected->type, [\App\Enums\CompetitionType::Champions, \App\Enums\CompetitionType::Europa, \App\Enums\CompetitionType::Conference], true))
                                        <x-ui.text size="sm" class="text-xs text-ui-muted">{{ __('A team can play in only one European competition, so teams already added elsewhere are not proposed.') }}</x-ui.text>
                                    @endif
                                    <div class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                        @foreach ($this->suggestions as $row)
                                            <div class="flex items-center gap-3 py-1.5 text-sm" wire:key="sug-{{ $row['team']->id }}">
                                                <span class="min-w-0 flex-1 truncate">{{ $row['team']->name }}</span>
                                                @if ($row['history'])
                                                    <x-ui.badge size="sm" color="amber">
                                                        {{ __('Previous season') }}
                                                    </x-ui.badge>
                                                @endif
                                                <span class="text-xs text-zinc-400">#{{ $row['team']->position }} &middot; {{ $row['team']->league->label() }}</span>
                                                <x-ui.btn size="xs" icon="plus" wire:click="addTeam({{ $row['team']->id }})">{{ __('Add') }}</x-ui.btn>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                        @endcan
                    @elseif ($fixed)
                        <x-ui.text class="text-sm text-amber-600 dark:text-amber-400">
                            {{ __('Clear the fixtures before changing the participants.') }}
                        </x-ui.text>
                    @endif

                    {{-- Terminarz --}}
                    @if ($selected->type->size() !== null && $this->isOpen)
                        @can(\App\Enums\Permission::SeasonEdit->value)
                            <div class="flex flex-wrap gap-2 border-t border-ui-line pt-4 ">
                                @if ($fixed)
                                    <x-ui.btn size="sm" icon="trash"
                                        x-on:click="$dispatch('confirm-action', { message: {{ \Illuminate\Support\Js::from(__('All fixtures of this competition will be deleted.')) }}, confirm: {{ \Illuminate\Support\Js::from(__('Clear the fixtures')) }}, danger: true, run: () => $wire.clearFixtures() })">
                                        {{ __('Clear the fixtures') }}</x-ui.btn>
                                @else
                                    <x-ui.btn size="sm" variant="primary" icon="bolt"
                                        wire:click="generateFixtures"
                                        :disabled="$selected->entries_count !== $selected->type->size()">
                                        {{ __('Generate fixtures') }}
                                    </x-ui.btn>
                                @endif
                            </div>
                        @endcan
                    @endif
                </x-ui.card>
            @endif
        </div>
    @endif

    {{-- Modal: nowe rozgrywki --}}
    <x-ui.modal name="competition-form" class="w-full md:w-[28rem]">
        <form wire:submit="create" class="space-y-6">
            <x-ui.heading size="lg">{{ __('New competition') }}</x-ui.heading>

            <div>
                <x-ui.select wire:model="newType" :label="__('Competition')">
                    @foreach ($this->availableTypes as $type)
                        <x-ui.select.option :value="$type->value">{{ $type->label() }}</x-ui.select.option>
                    @endforeach
                </x-ui.select>
                <x-ui.error name="newType" />
            </div>

            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost" type="button">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="primary" type="submit">{{ __('Create') }}</x-ui.btn>
            </div>
        </form>
    </x-ui.modal>

    {{-- Modal: usuwanie rozgrywek --}}
    <x-ui.modal name="delete-competition" class="min-w-[22rem]">
        <div class="space-y-6">
            <div>
                <x-ui.heading size="lg">{{ __('Delete competition?') }}</x-ui.heading>
                <x-ui.text class="mt-2">
                    {{ __('The competition :name with its teams and fixtures will be deleted.', ['name' => $deleteName]) }}
                </x-ui.text>
            </div>

            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.hold-btn x-on:held="$wire.delete()">{{ __('Delete') }}</x-ui.hold-btn>
            </div>
        </div>
    </x-ui.modal>
</div>
