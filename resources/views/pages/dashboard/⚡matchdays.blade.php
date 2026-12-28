<?php

use App\Enums\MatchdayStatus;
use App\Enums\Permission;
use App\Enums\SeasonStatus;
use App\Models\LechMatch;
use App\Models\Matchday;
use App\Models\Season;
use App\Support\Audit;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Kolejki sezonu = 9 rzeczywistych meczów Lecha (regulamin, punkty 1 i 3).
 * Sezon dostaje przy utworzeniu 9 kolejek z „meczami bez nazwy” w kalendarzu Lecha (Season::createPlaceholderMatches).
 * Admin uzupełnia mecz kolejki od razu tutaj (rywal, gospodarz, rozgrywki, termin) albo wybiera inny mecz z kalendarza.
 * Dane meczu są kopiowane do kolejki (Matchday::assignMatch), typy graczy zostają.
 * Inny mecz z kalendarza w uzupełnionej kolejce (28.12.2026): typy, składy, pytania i odpowiedzi idą za meczem
 * (Season::replaceMatch), chyba że admin zostawi je w kolejce (ten sam mecz w nowym terminie, przełożony mecz).
 * Uprawnienia: podgląd season-list, zmiany season-edit (bez nowych uprawnień w bazie).
 */
new class extends Component {
    // Wybrany sezon (zapamiętany w adresie jako ?season=ID).
    #[Url(as: 'season', except: 0)]
    public int $seasonId = 0;

    // --- formularz edycji kolejki ---
    public ?int $matchdayId = null;
    public string $mode = 'edit'; // 'edit' = uzupełnij mecz kolejki, 'pick' = wybierz inny mecz z kalendarza
    public string $lechMatchId = '';
    public string $opponent = '';
    public bool $isHome = true;
    public string $competition = 'league';
    public string $kickoffAt = '';
    // Tryb „pick” w uzupełnionej kolejce: typy, pytania i odpowiedzi zostają w kolejce (true) albo idą za dotychczasowym meczem (false).
    public bool $keepData = false;

    /** Domyślnie pokazujemy sezon aktywny, a gdy go nie ma, ostatni z numerem. */
    public function mount(): void
    {
        if (!Season::whereKey($this->seasonId)->exists()) {
            $this->seasonId = Season::current()?->id ?? (int) Season::orderByDesc('number')->value('id');
        }
    }

    public function render(): View
    {
        return $this->view()->title(__('Matchdays'));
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

    #[Computed]
    public function matchdays()
    {
        return $this->season?->matchdays()->get() ?? collect();
    }

    /**
     * Trafność typów w rozegranych kolejkach: id kolejki => [typy, trafione rozstrzygnięcia %, dokładne %].
     *
     * @return array<int, array{tips: int, outcome: ?int, exact: ?int}>
     */
    #[Computed]
    public function accuracy(): array
    {
        $played = $this->matchdays->where('status', MatchdayStatus::Played)->keyBy('id');

        if ($played->isEmpty()) {
            return [];
        }

        $out = [];
        foreach (\App\Models\Tip::whereIn('matchday_id', $played->keys())->get(['matchday_id', 'lech_goals', 'opponent_goals'])->groupBy('matchday_id') as $id => $tips) {
            $m = $played[$id];
            $real = $m->lech_goals <=> $m->opponent_goals;
            $outcome = $tips->filter(fn($t) => ($t->lech_goals <=> $t->opponent_goals) === $real)->count();
            $exact = $tips->filter(fn($t) => $t->lech_goals === $m->lech_goals && $t->opponent_goals === $m->opponent_goals)->count();

            $out[$id] = [
                'tips' => $tips->count(),
                'outcome' => (int) round($outcome / $tips->count() * 100),
                'exact' => (int) round($exact / $tips->count() * 100),
            ];
        }

        return $out;
    }

    /**
     * Postęp kolejek do kart (mecz, typy, wynik): liczba typów każdej kolejki.
     *
     * @return array{tips: array<int, int>}
     */
    #[Computed]
    public function progress(): array
    {
        $ids = $this->matchdays->pluck('id');

        return [
            'tips' => \App\Models\Tip::whereIn('matchday_id', $ids)->selectRaw('matchday_id, count(*) as total')->groupBy('matchday_id')->pluck('total', 'matchday_id')->map(fn($n) => (int) $n)->all(),
        ];
    }

    /** Liczba uzupełnionych kolejek i najbliższy mecz. */
    #[Computed]
    public function stats(): array
    {
        $next = $this->matchdays->filter(fn(Matchday $m) => $m->isUpcoming())->sortBy('kickoff_at')->first();

        return [
            'filled' => $this->matchdays->filter(fn(Matchday $m) => $m->isFilled())->count(),
            'next' => $next,
        ];
    }

    /** Zakończony sezon jest tylko do odczytu. */
    #[Computed]
    public function isLocked(): bool
    {
        return $this->season?->status === SeasonStatus::Finished;
    }

    /* ==================================================================
     | TWORZENIE 9 KOLEJEK
     * ================================================================*/

    /**
     * Tworzy brakujące kolejki 1-9. Można wywołać wielokrotnie:
     * istniejące kolejki zostają nietknięte (nic się nie nadpisuje).
     */
    public function createMatchdays(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $season = Season::findOrFail($this->seasonId);

        if ($season->status === SeasonStatus::Finished) {
            $this->dispatch('ui-toast', text: __('This season is finished, its matchdays cannot be changed.'), variant: 'warning');

            return;
        }

        $created = DB::transaction(function () use ($season): int {
            // Mecze odłożone z poprzedniego sezonu (z typami) zostają pierwszymi kolejkami.
            $season->adoptParkedMatchdays();
            $existing = $season->matchdays()->pluck('number')->all();
            $created = 0;

            for ($n = 1; $n <= Matchday::PER_SEASON; $n++) {
                if (!in_array($n, $existing, true)) {
                    $season->matchdays()->create(['number' => $n]);
                    $created++;
                }
            }

            $season->createPlaceholderMatches();

            return $created;
        });

        if ($created > 0) {
            Audit::log('matchday.created', null, [], ['matchdays' => $created], $season->title);
        }

        unset($this->matchdays, $this->stats, $this->progress);
        $this->dispatch('ui-toast', text: __('Matchdays created.'), variant: 'success');
    }

    /* ==================================================================
     | EDYCJA KOLEJKI
     * ================================================================*/

    public function edit(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $matchday = $this->findMatchday($id);

        if (!$this->canChange($matchday)) {
            return;
        }

        $match = $matchday->lechMatch;

        $this->matchdayId = $matchday->id;
        $this->mode = 'edit';
        $this->lechMatchId = (string) ($matchday->lech_match_id ?? '');
        $this->opponent = (string) $match?->opponent;
        $this->isHome = $match?->is_home ?? true;
        $this->competition = \App\Enums\MatchCompetition::tryFrom((string) $match?->competition)?->value ?? \App\Enums\MatchCompetition::DEFAULT->value;
        $this->kickoffAt = $match?->kickoff_at?->format('Y-m-d\TH:i') ?? '';
        $this->keepData = false;
        $this->resetValidation();
        unset($this->availableMatches);

        $this->dispatch('ui-sheet', name: 'matchday-form');
    }

    /**
     * Wybór innego meczu w uzupełnionej kolejce: dotychczasowy mecz (z typami, pytaniami i odpowiedziami) albo null,
     * gdy kolejka jest pusta lub wybrany jest ten sam mecz.
     */
    #[Computed]
    public function replacedMatch(): ?Matchday
    {
        if ($this->matchdayId === null || $this->mode !== 'pick' || $this->lechMatchId === '') {
            return null;
        }

        $matchday = Matchday::with('lechMatch')->find($this->matchdayId);

        return $matchday !== null && $matchday->isFilled() && $matchday->lechMatch !== null && !$matchday->lechMatch->isPlaceholder()
            && (int) $matchday->lech_match_id !== (int) $this->lechMatchId ? $matchday : null;
    }

    /**
     * Domyślnie dane zostają w kolejce tylko dla meczu z tym samym rywalem albo w miejsce przełożonego meczu
     * (np. nowy termin dodany w kalendarzu jako osobny mecz). Inny rywal: dane idą za dotychczasowym meczem.
     */
    public function updatedLechMatchId(): void
    {
        unset($this->replacedMatch);
        $current = $this->replacedMatch;
        $picked = $current ? LechMatch::find((int) $this->lechMatchId) : null;

        $this->keepData = $current !== null && $picked !== null && (
            $current->lechMatch->postponed
            || mb_strtolower(trim((string) $current->opponent)) === mb_strtolower(trim((string) $picked->opponent))
        );
    }

    /**
     * Mecze z kalendarza do wyboru: wolne (bez kolejki) i z terminem w przyszłości albo bez terminu,
     * plus mecz obecnie przypisany do edytowanej kolejki.
     */
    #[Computed]
    public function availableMatches()
    {
        $current = $this->matchdayId ? Matchday::whereKey($this->matchdayId)->value('lech_match_id') : null;

        return LechMatch::query()
            ->where(fn($q) => $q->whereDoesntHave('matchday')->where(fn($q) => $q->whereNull('kickoff_at')->orWhere('kickoff_at', '>', now())))
            ->when($current, fn($q) => $q->orWhere('id', $current))
            ->orderByRaw('kickoff_at is null')
            ->orderBy('kickoff_at')
            ->get();
    }

    /**
     * Mecze z kalendarza po ostatnim meczu sezonu (bez kolejki): 1., 2., … kolejka następnego sezonu.
     * Pierwszy z nich wyznacza start następnego sezonu (19.12.2026).
     */
    #[Computed]
    public function nextSeasonMatches()
    {
        // Odłożone kolejki (z typami, season_id = null) i wolne mecze z kalendarza po ostatnim meczu sezonu, według daty.
        $parked = LechMatch::whereHas('matchday', fn ($q) => $q->whereNull('season_id'))->whereNotNull('kickoff_at')->get();
        $last = $this->matchdays->whereNotNull('kickoff_at')->max('kickoff_at');

        if ($last === null || $this->matchdays->contains(fn (Matchday $m) => $m->status !== MatchdayStatus::Played && $m->isEmptySlot())) {
            return $parked->sortBy('kickoff_at')->values();
        }

        $free = LechMatch::whereDoesntHave('matchday')->where('opponent', '!=', '')->where('postponed', false)
            ->where('kickoff_at', '>', $last)->orderBy('kickoff_at')->limit(Matchday::PER_SEASON)->get();

        return $parked->concat($free)->sortBy('kickoff_at')->take(Matchday::PER_SEASON)->values();
    }

    /**
     * Szybkie dodanie rywala z formularza kolejki: nazwa z pola „Rywal” i barwy (1–3 kolory hex),
     * bez przechodzenia do panelu Rywale. Istniejący rywal o tej nazwie dostaje nowe barwy.
     *
     * @param  array<int, string>  $colors
     */
    public function quickRival(array $colors): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $name = \Illuminate\Support\Str::squish($this->opponent);
        $colors = array_values(array_map(fn ($c) => mb_strtolower((string) $c), $colors));
        $valid = $name !== '' && mb_strlen($name) <= 80 && count($colors) >= 1 && count($colors) <= 3
            && collect($colors)->every(fn ($c) => preg_match('/^#[0-9a-f]{6}$/', $c) === 1);
        if (!$valid) {
            $this->dispatch('ui-toast', variant: 'warning', text: __('Pick one to three colours.'));

            return;
        }

        $rival = \App\Models\Rival::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        $rival ? $rival->update(['colors' => $colors]) : \App\Models\Rival::create(['name' => $name, 'colors' => $colors]);
        \App\Models\Rival::forgetColors();
        $this->dispatch('ui-toast', variant: 'success', text: __('Rival saved: :name', ['name' => $name]));
    }

    /**
     * Zapis kolejki. Tryb „edit”: dane meczu kolejki (zwykle „meczu bez nazwy”) zmieniamy w kalendarzu i kopiujemy do kolejki,
     * termin może zostać pusty. Tryb „pick”: wybrany mecz z kalendarza (z terminem, nieprzełożony).
     * Pilnujemy, żeby terminy rosły razem z numerami kolejek (kolejka 3 nie może być przed kolejką 2).
     */
    public function save(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if ($this->matchdayId === null) {
            $this->saveToQueue();

            return;
        }

        $matchday = $this->findMatchday((int) $this->matchdayId);

        if (!$this->canChange($matchday)) {
            return;
        }

        $match = $this->mode === 'pick' ? $this->pickedMatch() : $this->editedMatch($matchday);

        if ($match === null) {
            return;
        }

        $before = $this->snapshot($matchday);

        // Inny mecz w uzupełnionej kolejce: dotychczasowy mecz wychodzi z sezonu razem ze swoimi typami, pytaniami
        // i odpowiedziami, a wybrany dostaje nową kolejkę z nowymi pytaniami (Season::replaceMatch).
        unset($this->replacedMatch);
        if ($this->mode === 'pick' && !$this->keepData && $this->replacedMatch !== null) {
            $this->saveReplacement($matchday, $match);

            return;
        }

        DB::transaction(function () use ($matchday, $match): void {
            if (!$match->exists || $match->isDirty()) {
                $snapshot = $match->exists ? $this->matchSnapshot($match->fresh()) : [];
                $match->save();
                Audit::log($snapshot ? 'lech_match.updated' : 'lech_match.created', null, $snapshot, $this->matchSnapshot($match), $match->fixture());
            }

            $matchday->assignMatch($match);
        });

        // Kolejka meczów: nowa data może zmienić kolejność, kolejki układają się według dat (typy jadą z meczem).
        $moved = $this->season->reorderMatchdays();
        $matchday->refresh();

        $after = $this->snapshot($matchday);

        if ($before !== $after) {
            Audit::log('matchday.updated', null, $before, $after, $this->season->title . ', ' . __('matchday :n', ['n' => $matchday->number]));

            // Informacje systemowe: nowy albo przełożony mecz (rywal lub godzina), tylko dla kompletnych kolejek.
            // Szkic trafia do informacji dopiero przy publikacji (Matchday::publish).
            if ($matchday->isReady() && ($before['opponent'] !== $after['opponent'] || $before['kickoff_at'] !== $after['kickoff_at'])) {
                \App\Support\SystemFeed::record(
                    'matches',
                    filled($before['opponent']) ? 'Match updated: :fixture (matchday :number, :date)' : 'Match added: :fixture (matchday :number, :date)',
                    ['fixture' => $matchday->fixture, 'number' => $matchday->number, 'date' => $matchday->kickoff_at->format('d.m.Y H:i')],
                    'results',
                    ['round' => $matchday->number],
                );
            }
        }

        $this->dispatch('ui-sheet', name: 'matchday-form', open: false);
        $this->resetForm();
        unset($this->matchdays, $this->stats, $this->progress);

        $this->dispatch('ui-toast', text: isset($moved[$matchday->id])
            ? __('Matchday saved. The match moved to matchday :number (matchdays follow the match dates).', ['number' => $matchday->number])
            : __('Matchday saved.'), variant: 'success');
    }

    private function saveReplacement(Matchday $matchday, LechMatch $match): void
    {
        $dropped = $matchday->fixture;
        $fresh = $this->season->replaceMatch($matchday, $match);

        Audit::log('matchday.updated', null, ['fixture' => $dropped], ['fixture' => $fresh->fixture], $this->season->title . ', ' . __('matchday :n', ['n' => $fresh->number]));

        $this->dispatch('ui-sheet', name: 'matchday-form', open: false);
        $this->resetForm();
        unset($this->matchdays, $this->stats, $this->progress, $this->accuracy);

        $this->dispatch('ui-toast', variant: 'success', text: __(':fixture is matchday :number with new questions to publish. :dropped left the season with its tips, questions and answers and waits as a matchday of the next season.', [
            'fixture' => $fresh->fixture,
            'number' => $fresh->number,
            'dropped' => $dropped,
        ]));
    }

    /**
     * „Dodaj mecz do kolejki”: formularz bez wybranej kolejki. Mecz trafia na miejsce według daty (Season::placeMatch),
     * dalsze kolejki przesuwają się razem z typami. Mecz późniejszy niż wszystkie przy pełnym sezonie czeka na następny sezon.
     */
    public function addToQueue(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        if ($this->isLocked) {
            $this->dispatch('ui-toast', text: __('This season is finished, its matchdays cannot be changed.'), variant: 'warning');

            return;
        }

        $this->resetForm();
        $this->competition = \App\Enums\MatchCompetition::Friendly->value;
        unset($this->availableMatches);
        $this->dispatch('ui-sheet', name: 'matchday-form');
    }

    private function saveToQueue(): void
    {
        $season = Season::findOrFail($this->seasonId);

        if ($this->isLocked) {
            return;
        }

        $match = $this->mode === 'pick' ? $this->pickedMatch() : $this->editedMatch(null);

        if ($match === null) {
            return;
        }

        if ($match->kickoff_at === null) {
            $this->addError($this->mode === 'pick' ? 'lechMatchId' : 'kickoffAt', __('A match added to the schedule needs a kickoff.'));

            return;
        }

        if (!$match->exists || $match->isDirty()) {
            $match->save();
            Audit::log('lech_match.created', null, [], $this->matchSnapshot($match), $match->fixture());
        }

        $result = $season->placeMatch($match);

        $this->dispatch('ui-sheet', name: 'matchday-form', open: false);
        $this->resetForm();
        unset($this->matchdays, $this->stats, $this->progress, $this->accuracy);

        if ($result['matchday'] === null) {
            $this->dispatch('ui-toast', variant: 'success', text: __(':fixture is later than every match of this season: it waits in the calendar as matchday 1 of the next season.', ['fixture' => $match->fixture()]));

            return;
        }

        $text = __(':fixture is matchday :number. Later matchdays moved by one, tips stay with their matches.', ['fixture' => $match->fixture(), 'number' => $result['matchday']->number]);
        if ($result['dropped'] !== null) {
            $text .= ' ' . __(':fixture left the season and waits with its tips and squads as matchday 1 of the next season.', ['fixture' => $result['dropped']]);
        }
        $this->dispatch('ui-toast', variant: 'success', text: $text);
    }

    /**
     * Ostrzeżenie w formularzu „Dodaj mecz do kolejki”: który mecz wypadnie z sezonu przy tej dacie (gdy nie ma pustej kolejki).
     */
    #[Computed]
    public function queueWarning(): ?string
    {
        if ($this->matchdayId !== null || !$this->season) {
            return null;
        }

        $kickoff = $this->mode === 'pick'
            ? LechMatch::find((int) $this->lechMatchId)?->kickoff_at
            : (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $this->kickoffAt) ? \Carbon\Carbon::createFromFormat('Y-m-d\TH:i', $this->kickoffAt) : null);
        $drops = $this->season->placeDrops($kickoff);

        return $drops ? __('There is no empty matchday left, so :fixture (matchday :number) leaves the season. It waits with its tips and squads and becomes matchday 1 of the next season.', [
            'fixture' => $drops->fixture,
            'number' => $drops->number,
        ]) : null;
    }

    /** Wywoływana także przez @close modala, więc jest publiczna. */
    public function resetForm(): void
    {
        $this->reset('matchdayId', 'mode', 'lechMatchId', 'opponent', 'isHome', 'competition', 'kickoffAt', 'keepData');
        $this->resetValidation();
    }

    /** Tryb „pick”: mecz z kalendarza musi mieć termin i nie być przełożony. Kolejność kolejek ułoży się według dat. */
    private function pickedMatch(): ?LechMatch
    {
        $this->validate(['lechMatchId' => ['required', 'integer', Rule::in($this->availableMatches->pluck('id')->all())]], [], ['lechMatchId' => __('Match')]);

        $match = LechMatch::findOrFail((int) $this->lechMatchId);

        if ($match->postponed || $match->kickoff_at === null) {
            $this->addError('lechMatchId', __('This match is postponed or has no kickoff yet. Update it in the Lech calendar first.'));

            return null;
        }

        return $match;
    }

    /** Tryb „edit”: mecz kolejki (albo nowy, gdy kolejka nie ma meczu) z danymi z formularza, jeszcze niezapisany. */
    private function editedMatch(?Matchday $matchday): ?LechMatch
    {
        $this->opponent = \Illuminate\Support\Str::squish($this->opponent);

        $this->validate(
            [
                'opponent' => ['required', 'string', 'max:80'],
                'isHome' => ['boolean'],
                'competition' => ['required', Rule::enum(\App\Enums\MatchCompetition::class)],
                'kickoffAt' => ['nullable', 'date_format:Y-m-d\TH:i'],
            ],
            [],
            ['opponent' => __('Opponent'), 'competition' => __('Competition'), 'kickoffAt' => __('Kickoff')],
        );

        $kickoff = $this->kickoffAt !== '' ? \Carbon\Carbon::createFromFormat('Y-m-d\TH:i', $this->kickoffAt) : null;

        return ($matchday?->lechMatch ?? new LechMatch(['postponed' => false]))->fill([
            'opponent' => $this->opponent,
            'is_home' => $this->isHome,
            'competition' => $this->competition,
            'kickoff_at' => $kickoff,
        ]);
    }

    /** Pola meczu w kalendarzu do dziennika (jak w panelu kalendarza). */
    private function matchSnapshot(LechMatch $match): array
    {
        return [
            'opponent' => $match->opponent,
            'home_away' => $match->is_home ? __('Home') : __('Away'),
            'competition' => $match->competitionLabel(),
            'kickoff_at' => $match->kickoff_at?->format('Y-m-d H:i'),
        ];
    }

    /* ==================================================================
     | POMOCNICZE
     * ================================================================*/

    /** Kolejka musi należeć do wybranego sezonu (zabezpieczenie przed podmianą ID). */
    /** Publikacja szkicu: kolejka trafia do graczy i otwiera się typowanie. */
    public function publish(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $matchday = $this->findMatchday($id);

        if (!$this->canChange($matchday) || !$matchday->isFilled()) {
            return;
        }

        $matchday->publish();
        unset($this->matchdays);
        $this->dispatch('ui-toast', variant: 'success', text: __('Matchday :number is published, tipping is open.', ['number' => $matchday->number]));
    }

    private function findMatchday(int $id): Matchday
    {
        return Matchday::where('season_id', $this->seasonId)->findOrFail($id);
    }

    /** Zakończony sezon i rozegrana kolejka są zablokowane. */
    private function canChange(Matchday $matchday): bool
    {
        if ($this->isLocked) {
            $this->dispatch('ui-toast', text: __('This season is finished, its matchdays cannot be changed.'), variant: 'warning');

            return false;
        }

        if ($matchday->status === MatchdayStatus::Played) {
            $this->dispatch('ui-toast', text: __('A played matchday cannot be edited.'), variant: 'warning');

            return false;
        }

        return true;
    }

    /** Pola zapisywane w dzienniku (do porównania "było -> jest"). */
    private function snapshot(Matchday $matchday): array
    {
        return [
            'opponent' => $matchday->opponent,
            'home_away' => $matchday->is_home ? __('Home') : __('Away'),
            'competition' => $matchday->competitionLabel(),
            'kickoff_at' => $matchday->kickoff_at?->format('Y-m-d H:i'),
            'status' => $matchday->status->label(),
        ];
    }

    /** Akcje Livewire to osobne żądania, więc uprawnienie sprawdzamy w każdej z nich. */
    private function authorizeAbility(Permission $permission): void
    {
        abort_unless(auth()->user()?->can($permission->value), 403);
    }
};
?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    @include('partials.matchday-tabs', ['tab' => 'matchdays'])


    {{-- Baner: sezon, postęp kolejek i najbliższy mecz; wybór sezonu pod spodem --}}
    @php
        $playedCount = $this->matchdays->where('status', \App\Enums\MatchdayStatus::Played)->count();
        $next = $this->season ? $this->stats['next'] : null;
    @endphp
    <x-admin-hero :title="__('Matchdays')" icon="calendar"
        :subtitle="__('One real Lech match per matchday. Every competition of the season tips the same match.')"
        :eyebrow="$this->season ? $this->season->title . ' · ' . $this->season->status->label() : null">
        @if ($this->season)
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <x-admin-hero-stat :label="__('Filled matchdays')" :value="$this->stats['filled'] . ' / ' . \App\Models\Matchday::PER_SEASON"
                    :percent="$this->stats['filled'] * 100 / \App\Models\Matchday::PER_SEASON" />
                <x-admin-hero-stat :label="__('Played matchdays')" :value="$playedCount . ' / ' . \App\Models\Matchday::PER_SEASON"
                    :percent="$playedCount * 100 / \App\Models\Matchday::PER_SEASON" />
                <x-admin-hero-stat :label="__('Next kickoff')" :value="$next?->kickoff_at?->translatedFormat('j M, H:i') ?? '—'" />
                <x-admin-hero-stat :label="__('Next opponent')" :value="$next ? ($next->opponent ?: '—') : '—'" class="[&_b]:truncate [&_b]:text-xl sm:[&_b]:text-2xl" />
            </div>
        @endif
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

    @if (!$this->season)
        {{-- Brak sezonów --}}
        <x-ui.card class="space-y-4">
            <x-ui.heading>{{ __('Create a season first.') }}</x-ui.heading>
            <div>
                <x-ui.btn variant="primary" :href="route('dashboard.seasons')" wire:navigate>
                    {{ __('Go to season setup') }}
                </x-ui.btn>
            </div>
        </x-ui.card>
    @else
        @if ($this->matchdays->isEmpty())
            {{-- Sezon bez kolejek: jeden przycisk tworzy wszystkie 9 --}}
            <x-ui.card class="space-y-4">
                <x-ui.heading>{{ __('No matchdays yet.') }}</x-ui.heading>

                @if (!$this->isLocked)
                    @can(\App\Enums\Permission::SeasonEdit->value)
                        <div>
                            <x-ui.btn variant="primary" icon="plus" wire:click="createMatchdays">
                                {{ __('Create 9 matchdays') }}
                            </x-ui.btn>
                        </div>
                    @endcan
                @endif
            </x-ui.card>
        @else
            {{-- Karty kolejek: pasek barw rywala, mecz, trzy kroki (mecz, typowanie, wynik) i szybkie akcje --}}
            @php
                $progress = $this->progress;
                $canEdit = auth()->user()->can(\App\Enums\Permission::SeasonEdit->value) && !$this->isLocked;
            @endphp
            {{-- Kolejka meczów: kolejki układają się według dat, nowy mecz (np. sparing) trafia na swoje miejsce --}}
            @if ($canEdit)
                <div class="flex flex-wrap items-center gap-3">
                    <x-ui.btn variant="primary" icon="plus" wire:click="addToQueue">{{ __('Add a match to the schedule') }}</x-ui.btn>
                    <x-ui.text class="text-sm">{{ __('Matchdays follow the match dates. Tips, squads and answers move with their match.') }}</x-ui.text>
                </div>
            @endif
            {{-- Telefon (20.12.2026): pasek numerów kolejek nad kartami, stuknięcie przewija do karty. Kolor = stan kolejki. --}}
            <nav class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 [scrollbar-width:none] md:hidden" aria-label="{{ __('Matchdays') }}">
                @foreach ($this->matchdays as $matchday)
                    @php
                        $chipPlayed = $matchday->status === \App\Enums\MatchdayStatus::Played;
                        $chipUrgent = !$chipPlayed && $matchday->kickoff_at && now()->gte($matchday->kickoff_at) && $matchday->status !== \App\Enums\MatchdayStatus::Postponed;
                    @endphp
                    <a href="#kolejka-{{ $matchday->number }}" @class([
                        'grid size-10 shrink-0 place-items-center rounded-xl font-display text-lg font-black ring-1 transition active:scale-95',
                        'bg-good/15 text-good ring-good/30' => $chipPlayed,
                        'bg-bad/15 text-bad ring-bad/40' => $chipUrgent,
                        'bg-club text-club-ink ring-club' => !$chipPlayed && !$chipUrgent && $next && $next->id === $matchday->id,
                        'bg-ui-surface text-ui-ink ring-ui-line' => !$chipPlayed && !$chipUrgent && !($next && $next->id === $matchday->id),
                    ]) title="{{ $matchday->opponent ?: __('No match yet.') }}">{{ $matchday->number }}</a>
                @endforeach
            </nav>
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                @foreach ($this->matchdays as $matchday)
                    @php
                        $played = $matchday->status === \App\Enums\MatchdayStatus::Played;
                        $started = $matchday->kickoff_at && now()->gte($matchday->kickoff_at);
                        $hasScore = $matchday->lech_goals !== null && $matchday->opponent_goals !== null;
                        $tips = $progress['tips'][$matchday->id] ?? 0;
                        $routeParams = ['season' => $this->season->id, 'matchday' => $matchday->number];
                        $draft = $matchday->is_draft && $matchday->isFilled() && !$played;
                        $isNext = $next && $next->id === $matchday->id;

                        // Kroki: [stan, tytuł, opis]; stan: done / todo / urgent / wait
                        $steps = [
                            [
                                $matchday->isFilled() ? 'done' : 'todo',
                                __('Match'),
                                $matchday->isFilled()
                                    ? $matchday->kickoff_at->translatedFormat('l, j F, H:i')
                                    : ($matchday->lech_match_id ? __('Unnamed match: add the opponent and the kickoff.') : __('No match yet.')),
                            ],
                            [
                                $started || $played ? 'done' : ($draft ? 'urgent' : ($matchday->isOpenForTips() ? 'wait' : 'todo')),
                                __('Tipping'),
                                $draft
                                    ? __('Draft: players do not see it yet. Add the questions and publish.')
                                    : ($matchday->isOpenForTips() ? __('Tips open') : __('Tips closed')) . ' · ' . __('Tips: :count', ['count' => $tips]),
                            ],
                            [
                                $played ? 'done' : ($started && $matchday->status !== \App\Enums\MatchdayStatus::Postponed ? 'urgent' : 'todo'),
                                __('Result and points'),
                                $played
                                    ? (isset($this->accuracy[$matchday->id]) ? __('Outcome :outcome%, exact :exact%', $this->accuracy[$matchday->id]) : __('Points counted'))
                                    : ($hasScore ? __('The score is saved, but the points are not counted yet.') : __('After the final whistle.')),
                            ],
                        ];
                        $dotColors = ['done' => 'bg-good', 'todo' => 'bg-ui-line', 'urgent' => 'bg-bad', 'wait' => 'bg-club'];
                        $stateLabels = ['done' => __('Done'), 'todo' => __('To do'), 'urgent' => __('Needs attention'), 'wait' => __('Waiting')];
                        $stripe = filled($matchday->opponent) ? \App\Models\Rival::stripe(\App\Models\Rival::colorsFor($matchday->opponent)) : '';
                    @endphp
                    <article wire:key="matchday-card-{{ $matchday->id }}" id="kolejka-{{ $matchday->number }}" @class([
                        'flex scroll-mt-20 flex-col overflow-hidden rounded-2xl border bg-ui-surface transition hover:shadow-lg',
                        'border-club ring-2 ring-club/30' => $isNext,
                        'border-ui-line' => !$isNext,
                    ])>
                        {{-- Głowa karty: granat jak na stronie głównej, numer kolejki, rywal i wynik --}}
                        <div class="lech-bar relative flex items-center gap-4 px-4 py-4">
                            <div class="grid size-12 shrink-0 place-items-center rounded-xl bg-white/10 font-display text-2xl font-black ring-1 ring-white/15">{{ $matchday->number }}</div>
                            <div class="min-w-0 flex-1">
                                <div class="truncate text-[11px] font-bold uppercase tracking-widest text-white/60">
                                    {{ $matchday->competitionLabel() ?? __('Matchday :number', ['number' => $matchday->number]) }}@if (filled($matchday->opponent)) · {{ $matchday->is_home ? __('Home') : __('Away') }}@endif
                                </div>
                                <div class="truncate font-display text-lg font-bold leading-tight">{{ filled($matchday->opponent) ? $matchday->opponent : __('No match yet.') }}</div>
                            </div>
                            <div class="flex shrink-0 flex-col items-end gap-1">
                                @if ($hasScore)
                                    <span class="rounded-lg bg-white/15 px-2.5 py-1 font-display text-xl font-bold tabular-nums">{{ $matchday->scoreLine() }}</span>
                                @endif
                                {{-- Na granatowej głowie karty jasne plakietki z kropką koloru: zwykłe (szare, bursztynowe) prawie znikały na ciemnym tle (24.12.2026). --}}
                                @php $statusDot = ['green' => 'bg-emerald-400', 'amber' => 'bg-amber-400'][$matchday->status->color()] ?? 'bg-white/60'; @endphp
                                <span class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-md bg-white/15 px-1.5 py-0.5 text-xs font-semibold text-white ring-1 ring-white/20">
                                    <span class="{{ $statusDot }} size-1.5 rounded-full"></span>{{ $matchday->status->label() }}
                                </span>
                                @if ($draft)
                                    <span class="inline-flex items-center whitespace-nowrap rounded-md bg-amber-400 px-1.5 py-0.5 text-xs font-bold text-amber-950">{{ __('Draft') }}</span>
                                @endif
                            </div>
                            @if ($stripe)
                                <span class="absolute inset-x-0 bottom-0 h-1" style="{{ $stripe }}"></span>
                            @endif
                        </div>

                        {{-- Postęp kolejki: jeden pasek z podpisem, wyraźnie oddzielony od pasa barw rywala --}}
                        @php
                            $stepStates = array_column($steps, 0);
                            $doneSteps = count(array_keys($stepStates, 'done', true));
                            $progressTone = $doneSteps === count($steps) ? 'bg-good' : (in_array('urgent', $stepStates, true) ? 'bg-bad' : 'bg-club');
                        @endphp
                        {{-- Rozegrana kolejka na telefonie: bez paska postępu i kroków (wynik jest w głowie karty), krótsza lista. --}}
                        <div @class(['mx-4 mt-4 rounded-xl bg-ui-raised/60 px-3 py-2.5 ring-1 ring-ui-line', 'hidden md:block' => $played])>
                            <div class="mb-1.5 flex items-center justify-between text-xs">
                                <span class="font-semibold text-ui-muted">{{ __('Matchday progress') }}</span>
                                <span class="font-bold tabular-nums">{{ $doneSteps }}/{{ count($steps) }}</span>
                            </div>
                            <div class="h-2 overflow-hidden rounded-full bg-ui-line" role="progressbar" aria-valuemin="0" aria-valuemax="{{ count($steps) }}" aria-valuenow="{{ $doneSteps }}">
                                <div class="{{ $progressTone }} h-full rounded-full transition-[width] duration-500" style="width: {{ round($doneSteps / max(1, count($steps)) * 100) }}%"></div>
                            </div>
                        </div>

                        <ol @class(['space-y-3 px-4 py-4', 'hidden md:block' => $played])>
                            @foreach ($steps as [$state, $title, $detail])
                                <li class="flex items-start gap-3">
                                    <span class="{{ $dotColors[$state] }} mt-1.5 size-2.5 shrink-0 rounded-full" title="{{ $stateLabels[$state] }}"></span>
                                    <div class="min-w-0">
                                        <div class="text-sm font-semibold">{{ $title }}</div>
                                        <div class="text-sm text-ui-muted">{{ $detail }}</div>
                                    </div>
                                </li>
                            @endforeach
                        </ol>

                        {{-- Akcje kolejki: najważniejsza (pierwszy niezałatwiony krok) jako główny przycisk --}}
                        <div class="mt-auto flex flex-wrap gap-2 border-t border-ui-line bg-ui-raised/40 px-4 py-3">
                            @if ($canEdit && $draft)
                                <x-ui.btn size="sm" variant="primary" icon="megaphone" wire:click="publish({{ $matchday->id }})"
                                    wire:confirm="{{ __('Publish matchday :number? Players will see it and tipping opens.', ['number' => $matchday->number]) }}">
                                    {{ __('Publish') }}
                                </x-ui.btn>
                            @endif
                            @if ($canEdit && !$played)
                                <x-ui.btn size="sm" icon="pencil-square" wire:click="edit({{ $matchday->id }})"
                                    :variant="$matchday->isFilled() || $draft ? 'filled' : 'primary'">
                                    {{ $matchday->isFilled() ? __('Edit match') : __('Fill in') }}
                                </x-ui.btn>
                            @endif
                            <x-ui.btn size="sm" variant="ghost" icon="question-mark-circle" :href="route('dashboard.questions', ['sezon' => $this->season->number, 'kolejka' => $matchday->number])" wire:navigate>
                                {{ __('Questions') }}
                            </x-ui.btn>
                            <x-ui.btn size="sm" variant="ghost" icon="check-badge" :href="route('dashboard.tips', $routeParams)" wire:navigate>
                                {{ __('Tips') }}
                            </x-ui.btn>
                            <x-ui.btn size="sm" :variant="$started && !$played ? 'primary' : 'ghost'" icon="flag" :href="route('dashboard.results', $routeParams)" wire:navigate>
                                {{ __('Result') }}
                            </x-ui.btn>
                            {{-- Grafika przed meczem na Facebooka (kampania, 18.11.2026): post i relacja do pobrania --}}
                            @if ($matchday->isFilled() && !$played)
                                <x-ui.btn size="sm" variant="ghost" icon="photo" :href="route('dashboard.matchday-graphic', [$matchday, 'post'])" :title="__('Graphic for a Facebook post (1080×1350)')">
                                    <span class="hidden sm:inline">{{ __('Post graphic') }}</span>
                                </x-ui.btn>
                                <x-ui.btn size="sm" variant="ghost" icon="device-phone-mobile" :href="route('dashboard.matchday-graphic', [$matchday, 'story'])" :title="__('Graphic for a story (1080×1920)')">
                                    <span class="hidden sm:inline">{{ __('Story') }}</span>
                                </x-ui.btn>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>

            {{-- 10. mecz i dalsze: czekają w kalendarzu na następny sezon, pierwszy z nich wyznacza start sezonu --}}
            @if ($this->nextSeasonMatches->isNotEmpty())
                <x-ui.card class="space-y-3">
                    <div>
                        <x-ui.heading>{{ __('Next season') }}</x-ui.heading>
                        <x-ui.text class="mt-1 text-sm">{{ __('The next season starts with its first match: :date.', ['date' => $this->nextSeasonMatches->first()->kickoff_at->translatedFormat('l j F, H:i')]) }}</x-ui.text>
                    </div>
                    <ol class="space-y-1 text-sm">
                        @foreach ($this->nextSeasonMatches as $i => $option)
                            <li class="flex gap-2"><span class="w-24 shrink-0 font-semibold">{{ __('Matchday :number', ['number' => $i + 1]) }}</span><span class="truncate">{{ $option->kickoff_at->format('d.m.Y H:i') }} · {{ $option->fixture() }} ({{ $option->competitionLabel() }})</span></li>
                        @endforeach
                    </ol>
                </x-ui.card>
            @endif

            {{-- Dobranie brakujących kolejek, gdyby któraś została usunięta z bazy --}}
            @if ($this->matchdays->count() < \App\Models\Matchday::PER_SEASON && !$this->isLocked)
                @can(\App\Enums\Permission::SeasonEdit->value)
                    <div>
                        <x-ui.btn icon="plus" wire:click="createMatchdays">{{ __('Create 9 matchdays') }}
                        </x-ui.btn>
                    </div>
                @endcan
            @endif
        @endif
    @endif

    {{-- Modal: edycja kolejki --}}
    <x-ui.modal name="matchday-form" class="w-full md:w-[30rem]" @close="$wire.resetForm()">
        <form wire:submit="save" class="space-y-6">
            <div>
                <x-ui.heading size="lg">{{ $matchdayId === null ? __('Add a match to the schedule') : __('Edit matchday') }}</x-ui.heading>
                <x-ui.text class="mt-1">{{ $this->season?->title }}</x-ui.text>
            </div>

            @if ($this->queueWarning)
                <x-ui.callout variant="warning" icon="exclamation-triangle">{{ $this->queueWarning }}</x-ui.callout>
            @endif

            <x-ui.radio.group wire:model.live="mode" variant="segmented">
                <x-ui.radio value="edit" :label="$matchdayId === null ? __('New match') : __('This match')" />
                <x-ui.radio value="pick" :label="__('Another match from the calendar')" />
            </x-ui.radio.group>

            @if ($mode === 'edit')
                {{-- Dane meczu kolejki: zapis zmienia mecz w kalendarzu Lecha i kolejkę, typy graczy zostają --}}
                {{-- Rywal z podpowiedziami po pierwszych literach; barwy albo „Nowy rywal” pokazują się po wyborze lub wyjściu z pola. --}}
                <x-rival-picker model="opponent" live />
                {{--
                    Rywal z bazy: pasek barw i skrót do edycji. Nowy rywal (brak w bazie): barwy wybiera się od razu tutaj
                    (do trzech kolorów) i zapisuje jednym przyciskiem, bez wychodzenia z formularza kolejki.
                --}}
                @if (filled(trim($opponent)))
                    @php $rivalColors = \App\Models\Rival::colorsFor($opponent); @endphp
                    @if ($rivalColors)
                        <a href="{{ route('dashboard.rivals', ['rywal' => trim($opponent)]) }}" target="_blank" rel="noopener"
                            class="-mt-4 inline-flex items-center gap-2 text-sm font-medium text-club hover:underline">
                            <span class="h-3 w-8 rounded-full ring-1 ring-ui-line" style="{{ \App\Models\Rival::stripe($rivalColors) }}"></span>
                            {{ __('Edit the rival’s colours') }}
                            <x-ui.icon name="arrow-right" variant="micro" class="size-4" />
                        </a>
                    @else
                        <div x-data="{ colors: ['#ffffff', '#000000'] }" wire:key="quick-rival-{{ md5(mb_strtolower(trim($opponent))) }}"
                            class="-mt-3 space-y-2 rounded-xl border border-dashed border-club/50 bg-club/5 p-3">
                            <div class="flex items-center gap-2 text-sm font-semibold">
                                <x-ui.icon name="sparkles" variant="mini" class="size-4 text-club" />{{ __('New rival: :name', ['name' => trim($opponent)]) }}
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <template x-for="(color, i) in colors" :key="i">
                                    <span class="inline-flex items-center rounded-lg ring-1 ring-ui-line">
                                        <input type="color" x-model="colors[i]" class="size-9 cursor-pointer rounded-lg border-0 bg-transparent p-0.5" :aria-label="'{{ __('Colour') }} ' + (i + 1)">
                                        <button type="button" x-show="colors.length > 1" x-on:click="colors.splice(i, 1)" class="px-1.5 text-ui-muted hover:text-bad" aria-label="{{ __('Remove') }}">×</button>
                                    </span>
                                </template>
                                <button type="button" x-show="colors.length < 3" x-on:click="colors.push('#888888')"
                                    class="grid size-9 place-items-center rounded-lg border border-dashed border-ui-line text-ui-muted hover:text-ui-ink" aria-label="{{ __('Add a colour') }}">
                                    <x-ui.icon name="plus" variant="micro" class="size-4" />
                                </button>
                                <span class="h-3 w-16 rounded-full ring-1 ring-ui-line"
                                    :style="'background: linear-gradient(to right, ' + colors.map((c, i) => c + ' ' + (i * 100 / colors.length) + '% ' + ((i + 1) * 100 / colors.length) + '%').join(', ') + ')'"></span>
                                <x-ui.btn size="sm" variant="primary" icon="check" class="ms-auto" x-on:click="$wire.quickRival(colors)">{{ __('Save the rival') }}</x-ui.btn>
                            </div>
                        </div>
                    @endif
                @endif
                <x-ui.switch wire:model="isHome" :label="__('Home match')" />
                <x-ui.select wire:model="competition" :label="__('Competition')">
                    @foreach (\App\Enums\MatchCompetition::options() as $value => $label)
                        <x-ui.select.option :value="$value">{{ $label }}</x-ui.select.option>
                    @endforeach
                </x-ui.select>
                <x-ui.input wire:model.live="kickoffAt" type="datetime-local" :label="__('Kickoff')"
                    :description="__('Polish time. Can be empty when the date is not known yet.')" />
            @else
                {{-- Mecz z kalendarza Lecha: dane meczu trafiają do kolejki, typy graczy zostają --}}
                <x-ui.select wire:model.live="lechMatchId" :label="__('Match')" :placeholder="__('Choose a match...')">
                    @foreach ($this->availableMatches as $option)
                        <x-ui.select.option :value="$option->id">
                            {{ $option->kickoff_at?->format('d.m.Y H:i') ?? __('No date') }} · {{ $option->fixture() }}
                            ({{ $option->competitionLabel() }}){{ $option->postponed ? ' · ' . __('Postponed') : '' }}
                        </x-ui.select.option>
                    @endforeach
                </x-ui.select>

                @if ($this->replacedMatch)
                    <x-ui.switch wire:model.live="keepData" :label="__('Tips, questions and answers stay in this matchday')"
                        :description="__('Turn on only when it is the same match with a new date (e.g. a postponed match added again).')" />
                    @if (!$keepData)
                        <x-ui.callout variant="warning" icon="exclamation-triangle">
                            {{ __(':fixture leaves the season with its tips, squads, questions and answers and waits as a matchday of the next season. The chosen match gets a new matchday with new questions to publish.', ['fixture' => $this->replacedMatch->fixture]) }}
                        </x-ui.callout>
                    @endif
                @endif

                <x-ui.text class="text-sm">
                    {{ __('Missing match? Add it in the') }}
                    <x-ui.link :href="route('dashboard.lech-calendar')" wire:navigate>{{ __('Lech calendar') }}</x-ui.link>.
                </x-ui.text>
            @endif

            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost" type="button">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="primary" type="submit">
                    <span wire:loading.remove wire:target="save">{{ __('Save changes') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                </x-ui.btn>
            </div>
        </form>
    </x-ui.modal>
</div>
