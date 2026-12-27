<?php

use App\Enums\CompetitionType;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Support\CupBracket;
use App\Support\EuropeanCup;
use App\Support\LiveScore;
use App\Support\PlayerStats;
use App\Support\Premium;
use App\Support\Rivals;
use App\Support\Standings;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Wyniki i tabele sezonu (dla wszystkich, także gości). Domyślnie sezon aktywny, a gdy go nie ma, ostatnio zakończony.
 * Strzałki w banerze przesuwają o jeden sezon wstecz albo do przodu (archiwum: sezony aktywne i zakończone).
 * Ligi i Liga podwórkowa: tabela + mecze wybranej kolejki. Puchar Polski: pasek rund, „Twoja droga”, karty meczów rundy
 * (partials/cup-fixture-card), objaśnienia i legenda jak w Lidze Legend. Puchary europejskie: pasek etapów, w kolejkach 1-5
 * tabele grup A-D z meczami kolejki, od 1/8 finału karty meczów jak w Pucharze Polski (EuropeanCup).
 * Kliknięcie zespołu otwiera okno ze statystykami (podstawowe i premium), kliknięcie meczu okno ze szczegółami
 * (widoczność jak w podglądzie rywali: przed zamknięciem typowania, po zamknięciu i po wynikach).
 * Uwaga: nie nazywaj własności "slots" ani "rows" – Livewire rezerwuje część nazw.
 */
new #[Layout('layouts::public')] class extends Component {
    use WithPagination;

    // Wybrane rozgrywki: stały klucz Competition::slug() (ekstraklasa, i-liga, puchar-polski, liga-legend …) albo FRIENDLIES.
    public string $key = '';

    /** Zakładka sparingów (11.12.2026): tabela sezonu i sparingi wybranej kolejki w barwach CompetitionColors 'friendlies'. */
    public const FRIENDLIES = 'sparingi';

    public int $round = 0;

    // Numer oglądanego sezonu; 0 = domyślny (aktywny albo ostatnio zakończony).
    public int $seasonNumber = 0;

    /** Zespół (season_teams.id) i mecz pokazywane w oknach. */
    public ?int $teamId = null;

    /** Na żywo: wersja stanu z LiveScore (odświeżenie po zmianie admina) i pojedynek w oknie (id meczu kolejki). */
    public int $liveVersion = 0;

    /** Etap meczu przy ostatnim odświeżeniu (zmienia się sam z zegarem, App\Support\LiveScore::phase). */
    public string $livePhase = '';

    public ?int $liveFixtureId = null;

    /** Długie tabele (Liga Legend, podwórkowa): do wyboru liczba zespołów na stronie. */
    public const TABLE_PER_PAGE_OPTIONS = [10, 20, 50, 100];

    /** Zespołów na stronie tabeli (jedna z TABLE_PER_PAGE_OPTIONS). */
    public int $tablePerPage = 20;

    /** Szybki filtr tabeli po nazwie zespołu (działa od 3 liter). */
    public string $tableSearch = '';

    /** Strona tabeli; 0 = automatycznie (strona z wyróżnionym zespołem albo pierwsza). */
    public int $tablePage = 0;

    /** Szukany zespół (season_teams.id, parametr ?team= z profilu zespołu): wyróżniony, a lista meczów otwiera się na jego stronie. */
    public ?int $focusTeamId = null;

    /**
     * Przyjazny adres: /results/sezon-2/ekstraklasa/kolejka-9. Stare adresy z parametrami (?c=league-1&round=9&s=2,
     * np. w informacjach systemowych) też działają, a po pierwszej zmianie w formularzu adres zmienia się na nowy.
     */
    public function mount(?string $season_slug = null, ?string $competition_slug = null, ?string $round_slug = null): void
    {
        $this->seasonNumber = (int) str_replace('sezon-', '', $season_slug ?? (string) request()->query('s', '0'));
        $this->round = (int) str_replace('kolejka-', '', $round_slug ?? (string) request()->query('round', '0'));
        $this->key = $competition_slug ?? $this->legacyKey((string) request()->query('c', ''));

        $this->normalize();
        // Panel partnera w prawej kolumnie pokazuje wybrane rozgrywki.
        $this->dispatch('results-competition', id: (int) $this->competition?->id);

        $this->describeForSearch();

        $team = (int) request()->query('team', '0');
        if ($team > 0) {
            $this->focusTeamId = $team;
            $this->openFocusPage();
        }
    }

    /** Strona listy meczów (po 32), na której gra szukany zespół w wybranej kolejce. */
    private function openFocusPage(): void
    {
        if (!$this->focusTeamId || !$this->competition) {
            return;
        }

        $ids = Fixture::where('competition_id', $this->competition->id)->where('round', $this->round)->orderBy('id')->pluck('id')->all();
        $own = Fixture::where('competition_id', $this->competition->id)->where('round', $this->round)
            ->where(fn($q) => $q->whereHas('home', fn($h) => $h->where('season_team_id', $this->focusTeamId))
                ->orWhereHas('away', fn($a) => $a->where('season_team_id', $this->focusTeamId)))
            ->value('id');
        $index = $own === null ? false : array_search($own, $ids, true);

        if ($index !== false) {
            $this->setPage(intdiv((int) $index, 32) + 1, 'matchesPage');
        }
    }

    /** Czy zespół wyróżniamy: zespół zalogowanego gracza albo szukany z profilu. */
    public function highlighted(?int $teamId): bool
    {
        return $teamId !== null && in_array($teamId, array_filter([$this->myTeamId, $this->focusTeamId]), true);
    }

    /** Stare klucze z parametru c (league-N, cup, swiss, c-ID) na klucze z adresu. */
    private function legacyKey(string $key): string
    {
        if ($key === '' || !$this->season) {
            return '';
        }

        $competition = Competition::where('season_id', $this->season->id)->get()->first(fn(Competition $c) => match ($c->type) {
            CompetitionType::League => $key === 'league-' . $c->tier,
            CompetitionType::Cup => $key === 'cup',
            CompetitionType::Swiss => $key === 'swiss',
            default => $key === 'c-' . $c->id,
        });

        return $competition?->slug() ?? '';
    }

    /** Adres strony dla sezonu, rozgrywek i kolejki (domyślnie bieżący wybór). */
    public function pageUrl(?int $round = null, ?int $seasonNumber = null): string
    {
        $number = $seasonNumber ?? $this->season?->number;

        if (!$number || $this->key === '') {
            return route('results');
        }

        return route('results', [
            'season_slug' => 'sezon-' . $number,
            'competition_slug' => $this->key,
            'round_slug' => 'kolejka-' . ($round ?? $this->round),
        ]);
    }

    /** Po zmianie wyboru podmieniamy adres w pasku przeglądarki bez przeładowania strony. */
    private function syncUrl(): void
    {
        // Inne rozgrywki, kolejka albo sezon: tabela wraca na stronę z wyróżnionym zespołem.
        $this->tablePage = 0;
        $this->js('history.replaceState(history.state, "", ' . json_encode($this->pageUrl()) . ')');
        // Panel meczu Lecha w prawej kolumnie pokazuje wybraną kolejkę.
        $this->dispatch('results-matchday', id: (int) $this->matchday?->id);
        $this->dispatch('results-competition', id: (int) $this->competition?->id);
    }

    /** Poprawia wybór rozgrywek i kolejki po wejściu na stronę albo po zmianie sezonu. */
    private function normalize(): void
    {
        // Domyślnie Ekstraklasa (pierwsza w kolejności CompetitionColors::order()).
        if (!array_key_exists($this->key, $this->options)) {
            $this->key = array_key_first($this->options) ?? '';
        }

        if ($this->round < 1 || $this->round > Matchday::PER_SEASON) {
            $played = (int) Matchday::where('season_id', $this->season?->id ?? 0)
                ->where('status', \App\Enums\MatchdayStatus::Played)->max('number');
            $this->round = max(1, $played);
            // Po rozliczeniu kolejki (13.12.2026) od razu następna kolejka, o ile w wybranych rozgrywkach ma już mecze
            // (Liga podwórkowa i Liga Legend losują pary dopiero przy rozliczeniu, puchary grają nie w każdej kolejce).
            // W trakcie kolejki to ta właśnie trwająca, więc widać tabelę na żywo.
            if ($played > 0 && $played < Matchday::PER_SEASON && $this->key !== self::FRIENDLIES && $this->hasNextRoundFixtures($played + 1)) {
                $this->round = $played + 1;
            }
            // Sparingi (12.12.2026): bez wybranej kolejki od razu kolejka z umówionymi, jeszcze nierozegranymi sparingami.
            if ($this->key === self::FRIENDLIES && ($next = $this->friendlyNextRound()) !== null) {
                $this->round = $next;
            }
        }
    }

    /** Czy kolejka $round istnieje w sezonie i wybrane rozgrywki mają w niej już mecze (np. wylosowane pary). */
    private function hasNextRoundFixtures(int $round): bool
    {
        if (!$this->season || !Matchday::where('season_id', $this->season->id)->where('number', $round)->exists()) {
            return false;
        }
        $competition = Competition::where('season_id', $this->season->id)->get()->first(fn(Competition $c) => $this->keyOf($c) === $this->key);

        return $competition !== null && Fixture::where('competition_id', $competition->id)->where('round', $round)->exists();
    }

    public function render(): View
    {
        return $this->view()->title($this->seoTitle());
    }

    /** Nazwa wybranych rozgrywek do tytułu i opisu strony (sparingi albo nazwa z rozgrywek). */
    private function seoCompetition(): ?string
    {
        if ($this->key === self::FRIENDLIES) {
            return __('Friendlies');
        }

        return $this->competition ? ($this->competition->name ?: $this->competition->type->label()) : null;
    }

    /**
     * Tytuł strony (SEO 24.12.2026): każdy adres wyników ma własny tytuł z rozgrywkami, kolejką i sezonem
     * („Ekstraklasa, kolejka 9 · Sezon 2”) zamiast jednego „Wyniki i tabele” dla wszystkich.
     */
    private function seoTitle(): string
    {
        $name = $this->seoCompetition();
        if ($name === null || !$this->season) {
            return __('Results and tables');
        }

        return __(':competition, matchday :number · :season', ['competition' => $name, 'number' => max(1, $this->round), 'season' => $this->season->title]);
    }

    /**
     * Opis i obrazek podglądu linku: rozgrywki, sezon i kolejka oraz mecz Lecha z tej kolejki z rywalem i wynikiem
     * („Lech Poznań – Legia Warszawa 2:1”), bo kibice szukają po nazwach rywali. Obrazek: tabela po kolejce
     * (ligi), a w pucharach i sparingach mecz Lecha z kolejki (OgImageController::match).
     */
    private function describeForSearch(): void
    {
        $name = $this->seoCompetition();
        if ($name === null || !$this->season) {
            return;
        }
        $round = max(1, $this->round);
        $text = ($this->hasTable ? __('Table and matches') : __('Matches')).': '.$name.' · '.$this->season->title.' · '.__('Matchday :number', ['number' => $round]).'.';
        if ($match = \App\Support\Seo::match($this->matchday)) {
            $text .= ' '.__('Lech match: :match.', ['match' => $match]);
        }
        \App\Support\Seo::description($text);

        if ($this->hasTable && $this->competition) {
            \App\Support\Seo::ogImage(route('og.table', ['competition' => $this->competition->id, 'round' => $round]));
        } elseif ($this->matchday?->isReady()) {
            \App\Support\Seo::ogImage(route('og.match', $this->matchday));
        }
    }

    public function updatedKey(): void
    {
        $this->resetPage('matchesPage');
        $this->syncUrl();
    }

    public function updatedRound(): void
    {
        $this->resetPage('matchesPage');
        $this->syncUrl();
    }

    /* ==================================================================
     | DANE
     * ================================================================*/

    /**
     * Numery sezonów do przeglądania (aktywny i zakończone), rosnąco.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function seasonNumbers(): array
    {
        return Season::whereIn('status', [SeasonStatus::Active->value, SeasonStatus::Finished->value])
            ->orderBy('number')
            ->pluck('number')
            ->map(fn ($number) => (int) $number)
            ->all();
    }

    /** Sezon domyślny: aktywny, a gdy go nie ma, ostatnio zakończony. */
    #[Computed]
    public function defaultSeasonNumber(): int
    {
        $active = Season::current()?->number;

        return (int) ($active ?? Season::where('status', SeasonStatus::Finished->value)->max('number'));
    }

    #[Computed]
    public function season(): ?Season
    {
        $number = in_array($this->seasonNumber, $this->seasonNumbers, true) ? $this->seasonNumber : $this->defaultSeasonNumber;

        return $number > 0 ? Season::where('number', $number)->first() : null;
    }

    /** Numer sezonu o $step dalej na liście archiwum (−1 starszy, 1 nowszy) albo null na krańcu. */
    public function neighbourSeason(int $step): ?int
    {
        $index = array_search($this->season?->number, $this->seasonNumbers, true);

        return $index === false ? null : ($this->seasonNumbers[$index + $step] ?? null);
    }

    /**
     * Strzałki w banerze: przejście o jeden sezon. Rozgrywki i kolejka zostają (klucz rozgrywek jest taki sam
     * w każdym sezonie), więc można porównać ten sam etap w różnych sezonach.
     */
    public function shiftSeason(int $step): void
    {
        $target = $this->neighbourSeason($step <=> 0);

        if ($target === null) {
            return;
        }

        $this->seasonNumber = $target;
        $this->teamId = null;

        unset($this->season, $this->options, $this->competition, $this->isCup, $this->hasTable, $this->table,
            $this->isEuropean, $this->groupTables, $this->isLegends, $this->myEntry, $this->myPath, $this->cupPath, $this->cupPlayed, $this->matchday, $this->matches, $this->myTeamId,
            $this->isFriendlies, $this->friendliesTable, $this->friendlyMatches, $this->friendlyList, $this->friendliesChampion);

        $this->normalize();
        $this->resetPage('matchesPage');
        $this->syncUrl();
    }

    /**
     * Strzałki w banerze: poprzednie albo następne rozgrywki w kolejności. Sezon i kolejka zostają.
     */
    public function shiftCompetition(int $step): void
    {
        $keys = array_keys($this->options);
        $index = array_search($this->key, $keys, true);
        $target = $index === false ? null : ($keys[$index + ($step <=> 0)] ?? null);

        if ($target === null) {
            return;
        }

        $this->key = $target;
        $this->teamId = null;
        unset($this->competition, $this->isCup, $this->hasTable, $this->table, $this->isEuropean, $this->groupTables, $this->isLegends, $this->myEntry,
            $this->myPath, $this->cupPath, $this->cupPlayed, $this->matches, $this->isFriendlies, $this->friendliesTable, $this->friendlyMatches, $this->friendlyList, $this->friendliesChampion);
        $this->updatedKey();
    }

    /** Strzałki w banerze: poprzednia albo następna kolejka (runda). Sezon i rozgrywki zostają. */
    public function shiftRound(int $step): void
    {
        $target = $this->round + ($step <=> 0);

        if ($target < 1 || $target > Matchday::PER_SEASON) {
            return;
        }

        $this->round = $target;
        unset($this->table, $this->tableMoves, $this->finalMoves, $this->legendsOut, $this->cupPlayed, $this->matchday, $this->matches, $this->friendlyMatches);
        $this->updatedRound();
    }

    /** klucz => nazwa rozgrywek sezonu */
    #[Computed]
    public function options(): array
    {
        if (!$this->season) {
            return [];
        }

        // Kolejność: ligi od Ekstraklasy do podwórkowej, Puchar Polski, LM, LE, LK, Liga Legend.
        $options = [];
        $competitions = Competition::where('season_id', $this->season->id)->orderBy('id')->get()
            ->sortBy(fn(Competition $c) => \App\Support\CompetitionColors::rank($c->trophyKey()));
        foreach ($competitions as $competition) {
            $options[$this->keyOf($competition)] = $competition->name;
        }
        // Sparingi na końcu, za Ligą Legend.
        if ($options !== [] && \App\Support\Friendlies::on()) {
            $options[self::FRIENDLIES] = __('Friendly matches');
        }

        return $options;
    }

    /** klucz rozgrywek => klucz barw (Competition::trophyKey()) do przycisków pod banerem */
    #[Computed]
    public function optionColors(): array
    {
        if (!$this->season) {
            return [];
        }

        return Competition::where('season_id', $this->season->id)->get()
            ->mapWithKeys(fn(Competition $c) => [$this->keyOf($c) => $c->trophyKey()])->all() + [self::FRIENDLIES => 'friendlies'];
    }

    /**
     * Najbliższa kolejka sezonu z umówionymi (przyjętymi), jeszcze nierozliczonymi sparingami; null, gdy takiej nie ma.
     */
    public function friendlyNextRound(): ?int
    {
        if (! $this->season) {
            return null;
        }
        $number = Matchday::where('season_id', $this->season->id)
            ->whereIn('id', \App\Models\Friendly::where('status', \App\Models\Friendly::ACCEPTED)->whereNull('settled_at')->select('matchday_id'))
            ->min('number');

        return $number !== null ? (int) $number : null;
    }

    /** Przejście do wskazanej kolejki (np. z karty sparingów do kolejki z umówionymi sparingami). */
    public function goToRound(int $round): void
    {
        if ($round < 1 || $round > Matchday::PER_SEASON || $round === $this->round) {
            return;
        }
        $this->round = $round;
        unset($this->table, $this->tableMoves, $this->finalMoves, $this->legendsOut, $this->cupPlayed, $this->matchday, $this->matches, $this->friendlyMatches);
        $this->updatedRound();
    }

    #[Computed]
    public function isFriendlies(): bool
    {
        return $this->key === self::FRIENDLIES;
    }

    /**
     * Sparingi: tabela sezonu (Friendlies::ranking, z umówionymi sparingami).
     *
     * @return list<array{user: \App\Models\User, played: int, won: int, drawn: int, lost: int, for: int, against: int, points: int}>
     */
    #[Computed]
    public function friendliesTable(): array
    {
        return $this->isFriendlies && $this->season ? \App\Support\Friendlies::ranking($this->season->id, null) : [];
    }

    /**
     * Sparingi wybranej kolejki (umówione i rozegrane): najpierw rozegrane, od najwięcej goli.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\Friendly>
     */
    #[Computed]
    public function friendlyMatches(): \Illuminate\Support\Collection
    {
        if (!$this->isFriendlies || !$this->matchday) {
            return collect();
        }

        return \App\Models\Friendly::with(['challenger:id,name,team_name', 'opponent:id,name,team_name', 'opponentBot:id,name'])
            ->where('matchday_id', $this->matchday->id)
            ->where('status', \App\Models\Friendly::ACCEPTED)
            ->get()
            // Od najciekawszych (11.12.2026): suma numerów obu drużyn na liście sezonu (FriendlyPairing::rank), bot na końcu.
            ->sortBy(fn (\App\Models\Friendly $f) => [$this->friendlyListNo((int) $f->challenger_id) + ($f->opponent_id ? $this->friendlyListNo((int) $f->opponent_id) : 100000), $f->id])
            ->values();
    }

    /**
     * Sparingi: numery graczy na liście sezonu z bieżących wyników (id gracza => numer), jak przy dobieraniu par.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function friendlyList(): array
    {
        return $this->isFriendlies && $this->season ? \App\Support\FriendlyPairing::rank($this->season->id) : [];
    }

    /** Numer gracza na liście sezonu (bez miejsca na liście: na końcu). */
    public function friendlyListNo(int $userId): int
    {
        return $this->friendlyList[$userId] ?? 10000;
    }

    /** Sparingi: Król Sparingów zakończonego sezonu. */
    #[Computed]
    public function friendliesChampion(): ?\App\Models\HallOfFameAward
    {
        return $this->isFriendlies && $this->season ? \App\Models\HallOfFameAward::with('user:id,name,team_name')->where('season_id', $this->season->id)
            ->where('trophy', \App\Support\HallOfFame::FRIENDLIES)->first() : null;
    }

    #[Computed]
    public function competition(): ?Competition
    {
        if (!$this->season) {
            return null;
        }

        return Competition::with('sponsor')->where('season_id', $this->season->id)->get()->first(fn(Competition $c) => $this->keyOf($c) === $this->key);
    }

    #[Computed]
    public function isCup(): bool
    {
        return $this->competition?->type === CompetitionType::Cup;
    }

    #[Computed]
    public function hasTable(): bool
    {
        return $this->competition !== null && !$this->isCup && !$this->isEuropean;
    }

    /** Liga Mistrzów, Europy albo Konferencji: grupy A-D, potem faza pucharowa (EuropeanCup). */
    #[Computed]
    public function isEuropean(): bool
    {
        return (bool) $this->competition?->type->isEuropean();
    }

    /**
     * Puchary europejskie: tabele grup z meczów fazy grupowej (litera => wiersze Standings).
     *
     * @return array<string, \Illuminate\Support\Collection<int, array<string, mixed>>>
     */
    #[Computed]
    public function groupTables(): array
    {
        return $this->isEuropean ? EuropeanCup::groupTables($this->competition, $this->liveTableFixtures()) : [];
    }

    /** Tabela po wybranej kolejce (mecze rund 1..N), zmiana kolejki w banerze zmienia też tabelę. Na żywo z wynikami „gdyby teraz”. */
    #[Computed]
    public function table()
    {
        return $this->hasTable ? Standings::for($this->competition, null, max(1, $this->round), $this->liveTableFixtures()) : collect();
    }

    /* ==================================================================
     | NA ŻYWO (App\Support\LiveScore)
     * ================================================================*/

    /** Stan kolejki na żywo, gdy oglądana kolejka właśnie trwa (po gwizdku, przed przeliczeniem). */
    #[Computed]
    public function live(): ?array
    {
        $matchday = $this->matchday;

        return LiveScore::isLive($matchday) ? LiveScore::snapshot($matchday) : null;
    }

    /** @return list<array{round: int, home_entry_id: int, away_entry_id: int|null, home_goals: int, away_goals: int}> */
    private function liveTableFixtures(): array
    {
        return $this->live && $this->competition && $this->matchday ? LiveScore::tableFixtures($this->matchday, $this->competition) : [];
    }

    /** Co 20 sekund (gdy strona jest widoczna): przeładowanie tylko wtedy, gdy admin coś zmienił. */
    public function livePing(): void
    {
        $matchday = $this->matchday;
        $version = $matchday ? LiveScore::version($matchday) : 0;
        // Etap i pięciominutowy odcinek zegara: szanse zmieniają się też z upływem czasu.
        $phase = $matchday ? LiveScore::phase($matchday).'.'.intdiv(now()->getTimestamp(), 300) : '';
        if ($version === $this->liveVersion && $phase === $this->livePhase) {
            $this->skipRender();

            return;
        }
        $this->liveVersion = $version;
        $this->livePhase = $phase;
    }

    /** Wpisy z meczem na żywo w tej kolejce: id wpisu => czy wynik jest już przesądzony. */
    #[Computed]
    public function liveEntries(): array
    {
        $out = [];
        foreach ($this->live['fixtures'] ?? [] as $fixture) {
            if ($fixture['competition_id'] === $this->competition?->id) {
                foreach ([$fixture['home_entry_id'], $fixture['away_entry_id']] as $entryId) {
                    if ($entryId !== null) {
                        $out[$entryId] = $fixture['decided'];
                    }
                }
            }
        }

        return $out;
    }

    /** Pojedynek na żywo w oknie: dane obu stron z LiveScore, nazwy z meczu kolejki. */
    #[Computed]
    public function liveDuel(): ?array
    {
        $fixture = $this->liveFixtureId ? ($this->live['fixtures'][$this->liveFixtureId] ?? null) : null;
        if ($fixture === null) {
            return null;
        }
        $model = Fixture::with(['home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name', 'competition'])->find($this->liveFixtureId);

        $duel = [
            'fixture' => $fixture,
            'home' => $this->live['sides'][$fixture['home_key']] ?? null,
            'away' => $fixture['away_key'] ? ($this->live['sides'][$fixture['away_key']] ?? null) : null,
            'home_name' => $model?->home?->seasonTeam?->name ?? '',
            'away_name' => $model?->away?->seasonTeam?->name ?? \App\Models\Fixture::virtualOpponent(),
            'competition' => $model?->competition?->name ?: $model?->competition?->type->label(),
            'mine' => $this->highlighted($model?->home?->season_team_id),
        ];

        // Zespół oglądającego zawsze po lewej: zamiana stron (najgorszy wynik gospodarza to odwrócony najlepszy gościa).
        if ($duel['away'] !== null && $this->highlighted($model?->away?->season_team_id)) {
            $duel = [
                'fixture' => ['home' => $fixture['away'], 'away' => $fixture['home'], 'worst' => array_reverse($fixture['best']), 'best' => array_reverse($fixture['worst'])] + $fixture,
                'home' => $duel['away'],
                'away' => $duel['home'],
                'home_name' => $duel['away_name'],
                'away_name' => $duel['home_name'],
                'mine' => true,
            ] + $duel;
        }

        return $duel;
    }

    /** Czy tabela ma filtr i strony: Liga Legend i podwórkowa (ligi 1-10 mają po 10 zespołów). */
    public function tableBrowsable(): bool
    {
        return $this->isLegends || $this->competition?->type === CompetitionType::Swiss;
    }

    public function perPage(): int
    {
        if (!$this->tableBrowsable()) {
            return max(1, $this->table->count());
        }

        return in_array($this->tablePerPage, self::TABLE_PER_PAGE_OPTIONS, true) ? $this->tablePerPage : 20;
    }

    /**
     * Wiersze tabeli po filtrze nazwy (od 3 liter), klucz = indeks w całej tabeli (miejsce − 1).
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    public function filteredTable()
    {
        $rows = $this->table->values();
        $needle = mb_strtolower(trim($this->tableSearch));

        if (!$this->tableBrowsable() || mb_strlen($needle) < 3) {
            return $rows;
        }

        return $rows->filter(fn (array $row) => str_contains(mb_strtolower((string) $row['team']->name), $needle));
    }

    /** Liczba stron tabeli (po perPage() zespołów, po filtrze). */
    public function tablePages(): int
    {
        return max(1, (int) ceil($this->filteredTable()->count() / $this->perPage()));
    }

    /** Wiersze oglądanej strony (klucz = indeks w całej tabeli). */
    public function tablePageRows()
    {
        return $this->filteredTable()->slice(($this->currentTablePage() - 1) * $this->perPage(), $this->perPage(), true);
    }

    public function updatedTableSearch(): void
    {
        $this->tablePage = 0;
    }

    public function updatedTablePerPage(): void
    {
        $this->tablePage = 0;
    }

    /** Oglądana strona tabeli: wybrana strzałkami albo ta, na której jest zespół gracza lub szukany zespół. */
    public function currentTablePage(): int
    {
        if ($this->tablePage > 0) {
            return min($this->tablePage, $this->tablePages());
        }

        $position = $this->filteredTable()->keys()->search(fn (int $index) => $this->highlighted($this->table->values()[$index]['team']->id));

        return $position === false ? 1 : intdiv((int) $position, $this->perPage()) + 1;
    }

    /** Strzałki pod tabelą: poprzednia albo następna strona. */
    public function shiftTablePage(int $step): void
    {
        $this->tablePage = max(1, min($this->tablePages(), $this->currentTablePage() + ($step <=> 0)));
    }

    /**
     * Zmiana miejsca względem tabeli po poprzedniej kolejce: id wpisu => o ile miejsc w górę (+) albo w dół (−).
     * Od kolejki 2 i tylko gdy wybrana kolejka ma już wyniki.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function tableMoves(): array
    {
        if (!$this->hasTable || $this->round < 2) {
            return [];
        }
        $hasResults = $this->liveTableFixtures() !== []
            || Fixture::where('competition_id', $this->competition->id)->where('round', $this->round)->whereNotNull('home_goals')->exists();
        if (!$hasResults) {
            return [];
        }

        $before = Standings::for($this->competition, null, $this->round - 1)->pluck('entry_id')->flip();
        $moves = [];
        foreach ($this->table->values() as $index => $row) {
            if (isset($before[$row['entry_id']])) {
                $moves[$row['entry_id']] = (int) $before[$row['entry_id']] - $index;
            }
        }

        return $moves;
    }

    /**
     * Ostatnia kolejka ligi z wynikami: awanse i spadki całego sezonu z czyszczeniem z botów
     * (Standings::seasonMoves), id miejsca na liście => 'up'/'down'. Wcześniej pusta tablica i zostają stałe strefy.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function finalMoves(): array
    {
        if (!$this->hasTable || !in_array($this->competition->type, [CompetitionType::League, CompetitionType::Swiss], true)
            || $this->round < (int) Fixture::where('competition_id', $this->competition->id)->max('round')) {
            return [];
        }

        return Standings::seasonMoves($this->competition->season_id);
    }

    #[Computed]
    public function isLegends(): bool
    {
        return $this->competition?->type === CompetitionType::Legends;
    }

    /** Wpis zespołu zalogowanego gracza w wybranych rozgrywkach (Liga Legend, puchary europejskie). */
    #[Computed]
    public function myEntry(): ?\App\Models\CompetitionEntry
    {
        if (!$this->competition || !$this->myTeamId) {
            return null;
        }

        return \App\Models\CompetitionEntry::where('competition_id', $this->competition->id)->where('season_team_id', $this->myTeamId)->first();
    }

    /**
     * Ligi, Liga podwórkowa, Liga Legend i puchary europejskie: mecze zespołu gracza w kolejnych kolejkach
     * (kolejka => lista meczów, w Lidze Legend dwa na kolejkę). Do bloków „Twoje mecze ligowe”,
     * „Twoje mecze w Lidze Legend” i „Twoje mecze w Europie”.
     *
     * @return array<int, list<Fixture>>
     */
    #[Computed]
    public function myPath(): array
    {
        if (!$this->myEntry || !($this->hasTable || $this->isEuropean)) {
            return [];
        }

        $entryId = $this->myEntry->id;
        $path = [];

        $fixtures = Fixture::query()
            ->with(['home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name'])
            ->where('competition_id', $this->competition->id)
            ->where(fn ($q) => $q->where('home_entry_id', $entryId)->orWhere('away_entry_id', $entryId))
            ->orderBy('round')
            ->orderBy('id')
            ->get();

        foreach ($fixtures as $fixture) {
            $path[$fixture->round][] = $fixture;
        }

        return $path;
    }

    /**
     * Liga Legend: id wpisu => kolejka, po której zespół odpadł (wyniki zostają w tabeli, wiersz jest wyszarzony).
     *
     * @return array<int, int>
     */
    #[Computed]
    public function legendsOut(): array
    {
        if (!$this->isLegends) {
            return [];
        }

        // Tylko odpadnięcia do wybranej kolejki (tabela pokazuje stan po niej).
        return \App\Models\CompetitionEntry::where('competition_id', $this->competition->id)
            ->whereNotNull('eliminated_round')
            ->where('eliminated_round', '<=', max(1, $this->round))
            ->pluck('eliminated_round', 'id')
            ->map(fn ($round) => (int) $round)
            ->all();
    }

    /**
     * Puchar Polski: mecze zespołu zalogowanego gracza w kolejnych rundach (runda => mecz).
     * Do paska „Twoja droga” i przypiętego meczu nad drabinką.
     *
     * @return array<int, Fixture>
     */
    #[Computed]
    public function cupPath(): array
    {
        if (!$this->isCup || !$this->myTeamId) {
            return [];
        }

        $entryId = \App\Models\CompetitionEntry::where('competition_id', $this->competition->id)
            ->where('season_team_id', $this->myTeamId)
            ->value('id');

        if (!$entryId) {
            return [];
        }

        return Fixture::query()
            ->with(['home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name'])
            ->where('competition_id', $this->competition->id)
            ->where(fn ($q) => $q->where('home_entry_id', $entryId)->orWhere('away_entry_id', $entryId))
            ->get()
            ->keyBy('round')
            ->all();
    }

    /** Puchar Polski: ile meczów wybranej rundy ma już wynik. */
    #[Computed]
    public function cupPlayed(): int
    {
        if (!$this->isCup) {
            return 0;
        }

        return Fixture::where('competition_id', $this->competition->id)->where('round', $this->round)->whereNotNull('home_goals')->count();
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        return $this->season ? Matchday::where('season_id', $this->season->id)->where('number', $this->round)->first() : null;
    }

    #[Computed]
    public function matches()
    {
        if (!$this->competition) {
            return null;
        }

        $page = Fixture::query()
            ->with(['home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name'])
            ->where('competition_id', $this->competition->id)
            ->where('round', $this->round)
            ->orderBy('id')
            ->paginate(32, pageName: 'matchesPage');

        // Na żywo: wynik „gdyby teraz” tylko w pamięci (is_live = wynik może się jeszcze zmienić).
        if ($live = $this->live) {
            foreach ($page->getCollection() as $fixture) {
                if ($row = $live['fixtures'][$fixture->id] ?? null) {
                    $fixture->home_goals = $row['home']['now'];
                    $fixture->away_goals = $row['away']['now'];
                    $fixture->setAttribute('is_live', ! $row['decided']);
                }
            }
        }

        return $page;
    }

    /** Statystyki pod tabelą i wynikami (App\Support\ResultsStats, 07.12.2026): oglądany sezon do wybranej kolejki. */
    #[Computed]
    public function seasonStats(): array
    {
        // Błąd statystyk nie może wyłączyć całej strony wyników: zapis w logu, bloków po prostu nie ma.
        try {
            return $this->competition ? \App\Support\ResultsStats::season($this->competition, $this->hasTable ? $this->table : collect(), max(1, $this->round), $this->myTeamId) : [];
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /** Statystyki wszystkich zakończonych sezonów tych rozgrywek (rekordy historii). */
    #[Computed]
    public function allStats(): array
    {
        try {
            return $this->competition ? \App\Support\ResultsStats::allSeasons($this->competition) : [];
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /** Id zespołu zalogowanego gracza na liście sezonu (do wyróżnienia w tabeli). */
    #[Computed]
    public function myTeamId(): ?int
    {
        if (!auth()->check() || !$this->season) {
            return null;
        }

        return SeasonTeam::where('season_id', $this->season->id)->where('user_id', auth()->id())->value('id');
    }

    /* ==================================================================
     | OKNA: ZESPÓŁ I MECZ
     * ================================================================*/

    public function showTeam(int $id): void
    {
        $this->teamId = $id;
        unset($this->teamCard);
        $this->dispatch('ui-sheet', name: 'duel-details', open: false);
        $this->dispatch('ui-sheet', name: 'team-details');
    }

    /** Szczegóły pojedynku w uniwersalnym oknie (pages::home.duel-modal w layoucie publicznym). */
    public function showFixture(int $id): void
    {
        if (isset($this->live['fixtures'][$id])) {
            $this->liveFixtureId = $id;
            unset($this->liveDuel);
            $this->dispatch('ui-sheet', name: 'live-duel');

            return;
        }
        $this->dispatch('show-duel', id: $id);
    }

    /** Statystyki zespołu w sezonie; część tylko dla premium (oglądającego). */
    #[Computed]
    public function teamCard(): ?array
    {
        if (!$this->teamId || !$this->season) {
            return null;
        }

        $team = SeasonTeam::with(['user:id,name,team_name,premium_until', 'bot:id,name'])
            ->where('season_id', $this->season->id)
            ->find($this->teamId);

        if (!$team) {
            return null;
        }

        $viewer = auth()->user();
        $premium = $viewer !== null && Premium::isActive($viewer);
        $index = $this->hasTable ? $this->table->search(fn($row) => $row['team']->id === $team->id) : false;

        return [
            'team' => $team,
            'place' => $index === false ? null : $index + 1,
            'count' => $this->table->count(),
            'stats' => PlayerStats::teamSeason($team, $this->season),
            'premium' => $premium,
            'owner_premium' => $team->user !== null && Premium::isActive($team->user),
            'favourite' => $premium && $team->user ? PlayerStats::favourites($team->user)['mine'] : null,
            'h2h' => $premium && $team->user_id !== $viewer?->id ? Rivals::headToHead($viewer, $team) : null,
        ];
    }

    /* ==================================================================
     | POMOCNICZE
     * ================================================================*/

    private function keyOf(Competition $competition): string
    {
        return $competition->slug();
    }
}; ?>

<div class="flex w-full flex-col gap-6">
    @php
        $older = $this->neighbourSeason(-1);
        $newer = $this->neighbourSeason(1);
        $archived = $this->season && $this->season->status !== \App\Enums\SeasonStatus::Active;
    @endphp
    @if ($this->isFriendlies && $this->season)
        @include('partials.friendlies-results-banner', ['round' => $round, 'older' => $older, 'newer' => $newer, 'archived' => $archived])
    @elseif ($this->competition)
        {{--
            Baner rozgrywek w ich barwach (App\Support\CompetitionColors): trofeum w odznace, nazwa rozgrywek i sezon,
            etap (kolejka albo runda) i strzałki: rozgrywki, kolejka, sezon. Zmiana jednego zostawia dwa pozostałe.
        --}}
        @php
            $colorKey = $this->competition->trophyKey();
            $dashed = \App\Support\CompetitionColors::dashed($colorKey) ? 'comp-dashed' : '';
            $bannerIcons = \App\Support\HallOfFame::iconUrls();
            $optionKeys = array_keys($this->options);
            $keyIndex = array_search($this->key, $optionKeys, true);
            $sponsor = $this->competition->sponsor;
            $arrowClass = 'flex size-8 items-center justify-center rounded-full bg-white/15 transition hover:bg-white/25 disabled:cursor-default disabled:opacity-30 disabled:hover:bg-white/15';
            $navs = [
                [__('Competition'), 'shiftCompetition', $keyIndex !== false && $keyIndex > 0, $keyIndex !== false && $keyIndex < count($optionKeys) - 1],
                [$this->isCup ? __('Round') : __('Matchday'), 'shiftRound', $round > 1, $round < \App\Models\Matchday::PER_SEASON],
                [__('Season'), 'shiftSeason', (bool) $older, (bool) $newer],
            ];
        @endphp
        {{-- Partner rozgrywek na telefonie i tablecie: osobny blok nad banerem. Na dużych ekranach jest w prawym panelu. --}}
        @if ($sponsor)
            <x-partner-block :competition="$this->competition" class="xl:hidden" />
        @endif
        {{-- Na dużych ekranach ta sama wysokość co blok partnera w prawym panelu. --}}
        <section class="comp-banner {{ $dashed }} relative rounded-2xl px-5 py-6 sm:px-8 xl:flex xl:min-h-[8.5rem] xl:items-center" style="{{ \App\Support\CompetitionColors::style($colorKey) }}">
            {{-- Nowy styl (02.12.2026): ukośne pasy jak na karcie meczu na stronie głównej --}}
            <div class="ui-stripes pointer-events-none absolute inset-0 rounded-2xl"></div>
            <div class="relative z-10 flex w-full flex-col gap-5 md:flex-row md:items-center md:justify-between">
                <div class="flex min-w-0 items-center gap-4">
                    {{-- Trofeum do zdobycia (11.12.2026: duże, nowe grafiki trofeów) --}}
                    <div class="comp-badge {{ $dashed }} flex size-24 shrink-0 items-center justify-center rounded-full shadow-lg sm:size-32" title="{{ __('Trophy to win') }}">
                        @if (isset($bannerIcons[$colorKey]))
                            <img src="{{ $bannerIcons[$colorKey] }}" alt="{{ __('Trophy') }}" title="{{ __('Trophy') }}" class="size-20 object-contain drop-shadow-lg sm:size-28">
                        @else
                            <x-ui.icon name="trophy" class="size-9" />
                        @endif
                    </div>
                    <div class="min-w-0 space-y-1">
                        <p class="comp-accent text-xs font-bold uppercase tracking-wider">
                            {{ $this->season->title }} – {{ $this->competition->type->stageLabel($round) }}
                            @if ($archived) · {{ __('Season archive') }} @endif
                        </p>
                        <h1 class="text-3xl font-semibold uppercase tracking-tight sm:text-4xl">
                            {{ $this->competition->name ?: $this->competition->type->label() }}
                        </h1>
                    </div>
                </div>

                {{-- Telefon: rozgrywki na całą szerokość, kolejka i sezon pół na pół (bez dziury w pierwszym rzędzie) --}}
                <div class="grid grid-cols-2 gap-2 md:flex md:flex-wrap">
                    @foreach ($navs as [$navLabel, $navMethod, $canBack, $canForward])
                        <div @class(['flex items-center justify-between gap-1.5 rounded-full bg-black/15 px-1.5 py-1 md:justify-start', 'col-span-2' => $loop->first])>
                            <button type="button" wire:click="{{ $navMethod }}(-1)" @disabled(!$canBack) class="{{ $arrowClass }}"
                                aria-label="{{ $navLabel }}: {{ __('Previous') }}" title="{{ __('Previous') }}">
                                <x-ui.icon name="chevron-left" variant="mini" />
                            </button>
                            <span class="min-w-16 text-center text-[11px] font-bold uppercase tracking-wider">{{ $navLabel }}</span>
                            <button type="button" wire:click="{{ $navMethod }}(1)" @disabled(!$canForward) class="{{ $arrowClass }}"
                                aria-label="{{ $navLabel }}: {{ __('Next') }}" title="{{ __('Next') }}">
                                <x-ui.icon name="chevron-right" variant="mini" />
                            </button>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    @else
    <x-page-banner :title="__('Results and tables')" :subtitle="$this->season?->title"
            :eyebrow="$archived ? __('Season archive') : \App\Support\ClubText::game()">
            {{-- Dyskretne strzałki archiwum: o jeden sezon wstecz albo do przodu --}}
            @if ($older || $newer)
                <x-slot:aside>
                    <div class="flex items-center gap-2">
                        <button type="button" wire:click="shiftSeason(-1)" @disabled(!$older)
                            title="{{ __('Previous season') }}" aria-label="{{ __('Previous season') }}"
                            class="flex size-9 items-center justify-center rounded-full bg-white/10 text-white transition hover:bg-white/20 disabled:cursor-default disabled:opacity-30 disabled:hover:bg-white/10">
                            <x-ui.icon name="chevron-left" variant="mini" />
                        </button>
                        <button type="button" wire:click="shiftSeason(1)" @disabled(!$newer)
                            title="{{ __('Next season') }}" aria-label="{{ __('Next season') }}"
                            class="flex size-9 items-center justify-center rounded-full bg-white/10 text-white transition hover:bg-white/20 disabled:cursor-default disabled:opacity-30 disabled:hover:bg-white/10">
                            <x-ui.icon name="chevron-right" variant="mini" />
                        </button>
                    </div>
                </x-slot:aside>
            @endif
        </x-page-banner>
    @endif

    @if (!$this->season || count($this->options) === 0)
        <x-ui.card>
            <x-ui.text>{{ __('There is no season to show yet.') }}</x-ui.text>
        </x-ui.card>
    @else
        {{--
            Wybór rozgrywek: jeden wąski pasek w kolorach strony. Ligi (Ekstraklasa … podwórkowa) zwinięte w menu,
            pozostałe rozgrywki jako zakładki. Barwa rozgrywek (CompetitionColors) tylko jako mała kropka.
            Zmiana rozgrywek zostawia kolejkę i sezon.
        --}}
        @php
            $leagueOptions = [];
            $otherOptions = [];
            foreach ($this->options as $optionKey => $optionName) {
                $optionColor = $this->optionColors[$optionKey] ?? 'league_1';
                if (str_starts_with($optionColor, 'league_')) {
                    $leagueOptions[$optionKey] = [$optionName, $optionColor];
                } else {
                    $otherOptions[$optionKey] = [$optionName, $optionColor];
                }
            }
            $leagueActive = array_key_exists($this->key, $leagueOptions);
            // Nowy styl (02.12.2026): ciemny pasek zakładek, aktywna zakładka ze złotym podkreśleniem (barwa akcentu klubu).
            $pill = 'inline-flex min-h-11 shrink-0 items-center gap-2 border-b-[3px] px-3 text-sm font-semibold transition';
            $pillOn = 'border-(--club-accent) text-white';
            $pillOff = 'border-transparent text-white/65 hover:text-white';
        @endphp
        <nav class="-mt-2 flex items-center gap-1 overflow-x-auto rounded-2xl bg-(--club-deep) px-2 shadow-sm [scrollbar-width:none]" aria-label="{{ __('Competition') }}">
            @if (count($leagueOptions) > 0)
                {{-- Lista lig (z ligami podwórkowymi jest ich kilkadziesiąt): rozwijana, przewijana. --}}
                <div class="relative" x-data="{ open: false }" @click.outside="open = false" @keydown.escape="open = false" @scroll.window="open = false" @resize.window="open = false">
                    <button type="button" @click="open = !open" :aria-expanded="open" class="{{ $pill }} {{ $leagueActive ? $pillOn : $pillOff }}">
                        @if ($leagueActive)
                            <span class="size-3 shrink-0 rounded-full" style="{{ \App\Support\CompetitionColors::dotStyle($leagueOptions[$this->key][1]) }}"></span>
                            {{ $leagueOptions[$this->key][0] }}
                        @else
                            {{ __('Leagues') }}
                        @endif
                        <x-ui.icon name="chevron-down" variant="micro" />
                    </button>
                    {{-- Lista poza paskiem (pasek przewija się w bok i przycinałby rozwijaną listę): pozycja liczona od przycisku --}}
                    <div x-show="open" x-cloak x-transition.origin.top.left x-ref="menu"
                        x-effect="if (open) { const r = $el.previousElementSibling.getBoundingClientRect(); $el.style.left = Math.max(8, r.left) + 'px'; $el.style.top = (r.bottom + 4) + 'px'; }"
                        class="fixed z-40 max-h-[60dvh] w-64 overflow-y-auto rounded-2xl border border-ui-line bg-ui-surface p-1 text-ui-ink shadow-xl">
                        @foreach ($leagueOptions as $optionKey => [$optionName, $optionColor])
                            <button type="button" @click="open = false" wire:click="$set('key', '{{ $optionKey }}')" wire:key="lg-opt-{{ $optionKey }}"
                                class="flex w-full items-center rounded-xl px-3 py-2 text-start text-sm hover:bg-ui-raised">
                                <span class="flex items-center gap-2">
                                    <span class="size-3 shrink-0 rounded-full" style="{{ \App\Support\CompetitionColors::dotStyle($optionColor) }}"></span>
                                    <span class="{{ $optionKey === $this->key ? 'font-bold' : '' }}">{{ $optionName }}</span>
                                </span>
                            </button>
                        @endforeach
                    </div>
                </div>
                <span class="mx-1 h-5 w-px shrink-0 bg-white/15"></span>
            @endif
            @foreach ($otherOptions as $optionKey => [$optionName, $optionColor])
                <button type="button" wire:click="$set('key', '{{ $optionKey }}')" wire:key="opt-{{ $optionKey }}"
                    class="{{ $pill }} {{ $optionKey === $this->key ? $pillOn : $pillOff }}"
                    @if ($optionKey === $this->key) aria-current="true" @endif>
                    <span class="size-3 shrink-0 rounded-full" style="{{ \App\Support\CompetitionColors::dotStyle($optionColor) }}"></span>
                    {{ $optionName }}
                </button>
            @endforeach
        </nav>

        @if ($this->isFriendlies)
            {{-- Gracz ze sparingami: jego mecze jak w Lidze Legend; reszta i goście: pasek kolejek (14.12.2026) --}}
            @php
                $myFriendlies = auth()->check() && $this->season
                    ? \App\Models\Friendly::of((int) auth()->id())->with(['matchday', 'challenger', 'opponent', 'opponentBot'])
                        ->where('status', \App\Models\Friendly::ACCEPTED)->whereHas('matchday', fn ($q) => $q->where('season_id', $this->season->id))
                        ->orderBy('id')->get()
                    : collect();
            @endphp
            @if ($myFriendlies->isNotEmpty())
                @include('partials.my-friendlies-path', [
                    'friendlies' => $myFriendlies,
                    'userId' => (int) auth()->id(),
                    'rounds' => \App\Models\Matchday::PER_SEASON,
                    'stageUrl' => fn (int $stage) => $this->pageUrl($stage),
                    'current' => $round,
                ])
            @else
            @include('partials.stage-strip', [
                'title' => __('Matchdays'),
                'rounds' => \App\Models\Matchday::PER_SEASON,
                'stageLabel' => fn (int $stage) => __('Matchday :number', ['number' => $stage]),
                'stageUrl' => fn (int $stage) => $this->pageUrl($stage),
                'current' => $round,
                'colorKey' => \App\Support\HallOfFame::FRIENDLIES,
            ])
            @endif
            {{-- Sparingi (11.12.2026): tabela jak w ligach i sparingi kolejki jak mecze kolejki --}}
            @include('partials.friendlies-results', ['round' => $round])
        @else

        {{-- Ligi, podwórkowa, Liga Legend i puchary europejskie: mecze zespołu gracza w kolejnych kolejkach (jak „Twoja droga” w pucharze) --}}
        @if ($this->myEntry && ($this->hasTable || $this->isEuropean))
            @php
                $pathEntry = $this->myEntry;
                $pathOut = $pathEntry->eliminated_round;
                if ($this->hasTable) {
                    $pathIndex = $this->table->search(fn ($row) => $row['entry_id'] === $pathEntry->id);
                    $pathStatus = $pathOut !== null
                        ? __('Knocked out after matchday :number', ['number' => $pathOut])
                        : ($pathIndex === false ? '' : __(':place. place of :count', ['place' => $pathIndex + 1, 'count' => $this->table->count()]));
                } else {
                    $pathStatus = match (true) {
                        $pathOut === \App\Support\EuropeanCup::GROUP_ROUNDS => __('Knocked out in the group stage'),
                        $pathOut !== null => __('Knocked out in: :round', ['round' => \App\Support\EuropeanCup::stageLabel($pathOut)]),
                        default => __('Group :group', ['group' => \App\Support\EuropeanCup::groupOf($pathEntry->seed)]),
                    };
                }
                $pathType = $this->competition->type;
            @endphp
            @include('partials.my-matches-path', [
                'title' => match (true) {
                    $this->isLegends => __('Your matches in Liga Legend'),
                    $this->isEuropean => __('Your matches in Europe'),
                    default => __('Your league matches'),
                },
                'status' => $pathStatus,
                'rounds' => \App\Models\Matchday::PER_SEASON,
                'perRound' => $this->isLegends ? 2 : 1,
                'path' => $this->myPath,
                'entryId' => $pathEntry->id,
                'eliminated' => $pathOut,
                'stageLabel' => fn (int $stage) => $this->hasTable ? __('Matchday :number', ['number' => $stage]) : \App\Support\EuropeanCup::stageLabel($stage),
                'stageUrl' => fn (int $stage) => $this->pageUrl($stage),
                'current' => $round,
                'colorKey' => $colorKey,
                'competitionName' => $this->competition->name ?: $this->competition->type->label(),
                'teamName' => $pathEntry->seasonTeam?->name ?? '',
            ])
        @elseif ($this->hasTable || $this->isEuropean)
            {{-- Bez własnego zespołu w rozgrywkach (i dla gości): pasek kolejek/etapów w tym samym wyglądzie (14.12.2026) --}}
            @include('partials.stage-strip', [
                'title' => $this->hasTable ? __('Matchdays') : __('Stages'),
                'rounds' => $this->isEuropean ? \App\Support\EuropeanCup::ROUNDS : \App\Models\Matchday::PER_SEASON,
                'stageLabel' => fn (int $stage) => $this->hasTable ? __('Matchday :number', ['number' => $stage]) : \App\Support\EuropeanCup::stageLabel($stage),
                'stageUrl' => fn (int $stage) => $this->pageUrl($stage),
                'current' => $round,
                'colorKey' => $colorKey,
            ])
        @endif

        @if ($this->live && $this->matchday)
            @include('partials.live-banner', ['live' => $this->live, 'matchday' => $this->matchday])
        @endif

        <div class="grid grid-cols-[minmax(0,1fr)] gap-6 {{ $this->hasTable ? 'lg:grid-cols-[minmax(0,1fr)_20rem]' : '' }}">
            {{-- ============ Tabela ============ --}}
            {{--
                Karta tabeli w barwach rozgrywek (jak grupy pucharów europejskich): kolorowa ramka obejmuje nagłówek
                („Tabela” i trofeum w kółku), nagłówek tabeli i stopkę z legendą; jasne są tylko wiersze.
            --}}
            @if ($this->hasTable)
                @php
                    $tableStyle = \App\Support\CompetitionColors::style($colorKey);
                @endphp
                <section data-share-target class="self-start overflow-hidden rounded-2xl p-1 shadow-md lg:self-stretch"
                    style="{{ $tableStyle }} background-image: repeating-linear-gradient(115deg, rgb(255 255 255 / 0.05) 0 14px, transparent 14px 28px), linear-gradient(140deg, var(--c-bg1), var(--c-bg2)); color: var(--c-ink); border: 2px solid var(--c-accent);">
                    <header class="flex items-center justify-between gap-2.5 px-3 pb-1.5 pt-2">
                        <div>
                            {{-- Nazwa rozgrywek w nagłówku, żeby na udostępnionej grafice było jasne, której tabeli dotyczy --}}
                            <h3 class="font-display text-base font-bold leading-tight">{{ $this->competition->name ?: $this->competition->type->label() }}</h3>
                            <p class="text-[11px] uppercase tracking-wider opacity-80">{{ __('Table') }} · {{ __('After matchday :number', ['number' => max(1, $round)]) }}</p>
                        </div>
                        <x-share-image :title="__('Table').' · '.($this->competition->name ?: $this->competition->type->label()).' · '.$this->season->title.' · '.__('After matchday :number', ['number' => max(1, $round)])" class="ms-auto" />
                        <span class="comp-badge {{ $dashed }} flex size-14 shrink-0 items-center justify-center rounded-full shadow">
                            @if (isset($bannerIcons[$colorKey]))
                                <img loading="lazy" decoding="async" src="{{ $bannerIcons[$colorKey] }}" alt="{{ __('Trophy') }}" title="{{ __('Trophy') }}" class="size-12 object-contain drop-shadow">
                            @else
                                <x-ui.icon name="trophy" variant="micro" />
                            @endif
                        </span>
                    </header>

                    @php
                        $tablePageNow = $this->currentTablePage();
                        $tablePageCount = $this->tablePages();
                        $tableFound = $this->filteredTable()->count();
                        $tableSize = $this->perPage();
                    @endphp
                    {{-- Liga Legend i podwórkowa: szybki filtr nazwy (od 3 liter) i liczba zespołów na stronie --}}
                    @if ($this->tableBrowsable())
                        <div class="flex flex-wrap items-center gap-2 px-2 pb-2">
                            <label class="relative min-w-0 flex-1">
                                <span class="sr-only">{{ __('Find a team') }}</span>
                                <input type="search" wire:model.live.debounce.300ms="tableSearch" placeholder="{{ __('Find a team (min. 3 letters)') }}"
                                    class="w-full rounded-lg border-0 bg-white/90 px-3 py-1.5 text-sm text-ui-ink shadow-inner placeholder:text-zinc-500 focus:outline-none focus:ring-2 focus:ring-white/70 dark:bg-zinc-900/90">
                            </label>
                            <div class="flex shrink-0 items-center gap-1 text-xs" role="group" aria-label="{{ __('Teams per page') }}">
                                @foreach ($this::TABLE_PER_PAGE_OPTIONS as $option)
                                    <button type="button" wire:click="$set('tablePerPage', {{ $option }})"
                                        class="{{ $tableSize === $option ? 'comp-badge font-bold shadow' : 'bg-black/20 hover:bg-black/30' }} rounded-md px-2 py-1 tabular-nums transition">{{ $option }}</button>
                                @endforeach
                            </div>
                        </div>
                    @endif
                    @php
                        // Kolumna miejsca tak wąska, jak się da (25.12.2026): miejsce na strzałkę zmiany tylko wtedy, gdy ktoś na tej
                        // stronie tabeli ją ma (albo odpadł z Ligi Legend), a szersze numery dopiero od 100 zespołów.
                        $tableRows = $this->tablePageRows();
                        $hasMoves = $tableRows->contains(fn ($row) => ($this->tableMoves[$row['entry_id']] ?? 0) !== 0 || isset($this->legendsOut[$row['entry_id']]));
                        $wideNumbers = $this->table->count() >= 100;
                        $numberWidth = $wideNumbers ? 'w-8' : 'w-6';
                        [$placeWidth, $teamStart] = match (true) {
                            $wideNumbers && $hasMoves => ['w-16 min-w-16 max-w-16', 'start-16'],
                            $wideNumbers => ['w-11 min-w-11 max-w-11', 'start-11'],
                            $hasMoves => ['w-14 min-w-14 max-w-14', 'start-14'],
                            default => ['w-9 min-w-9 max-w-9', 'start-9'],
                        };
                    @endphp
                    <div class="overflow-x-auto">
                        {{-- Odstępy zerowe: linie między wierszami rysują komórki (ciągłe na całą szerokość) --}}
                        <table class="w-full border-separate border-spacing-0 text-sm">
                            <thead class="comp-thead text-[11px] uppercase">
                                <tr>
                                    {{--
                                        Miejsce, herb i nazwa stoją w miejscu przy przewijaniu w bok (24.12.2026). „#” ma tę samą
                                        szerokość i wyrównanie co numery, więc stoi dokładnie nad nimi.
                                    --}}
                                    <th class="pin-cell pin-comp sticky start-0 z-10 {{ $placeWidth }} py-1.5 ps-2 pe-0 text-left">
                                        <span class="block {{ $numberWidth }} text-right">#</span>
                                    </th>
                                    <th class="pin-cell pin-comp award-sticky sticky {{ $teamStart }} z-10 px-2 py-1.5 text-left max-md:w-40 max-md:min-w-40 max-md:max-w-40">{{ __('Team') }}</th>
                                    <th class="px-1.5 py-1.5 text-right" title="{{ __('Matches played') }}">{{ __('P') }}</th>
                                    <th class="px-1.5 py-1.5 text-right" title="{{ __('Won') }}">{{ __('W') }}</th>
                                    <th class="px-1.5 py-1.5 text-right" title="{{ __('Drawn') }}">{{ __('D') }}</th>
                                    <th class="px-1.5 py-1.5 text-right" title="{{ __('Lost') }}">{{ __('L') }}</th>
                                    <th class="px-1.5 py-1.5 text-right" title="{{ __('Goals') }}">{{ __('Goals') }}</th>
                                    <th class="px-1.5 py-1.5 text-right" title="{{ __('Exact tips') }}">{{ __('Ex.') }}</th>
                                    <th class="px-1.5 py-1.5 text-right" title="{{ __('Bonus') }}">{{ __('Bon.') }}</th>
                                    <th class="px-3 py-1.5 text-right">{{ __('Pts') }}</th>
                                </tr>
                            </thead>
                            <tbody class="bg-ui-surface text-ui-ink">
                                @forelse ($tableRows as $index => $row)
                                    @php
                                        // Po ostatniej kolejce belki wynikają z faktycznych awansów i spadków (razem z zamianami za boty).
                                        $zone = $this->finalMoves !== []
                                            ? ($this->finalMoves[$row['team']->id] ?? null)
                                            : \App\Support\Standings::zone($this->competition, $index + 1, $this->table->count());
                                        // Mistrz: pierwsze miejsce Ekstraklasy (w trakcie sezonu prowadzący).
                                        if ($zone === null && $index === 0 && $this->competition->type === \App\Enums\CompetitionType::League && (int) $this->competition->tier === 1 && !$this->tableBrowsable()) {
                                            $zone = 'champion';
                                        }
                                        // Belka strefy jako cień w pierwszej komórce: obramowanie wiersza (tr) przy tabeli z odstępami się nie rysuje.
                                        $zoneBar = match ($zone) {
                                            'up' => 'shadow-[inset_4px_0_0_#22c55e]',
                                            'down' => 'shadow-[inset_4px_0_0_#ef4444]',
                                            'champion' => 'shadow-[inset_4px_0_0_#fbbf24]',
                                            default => '',
                                        };
                                        $zoneClass = '';
                                        // Liga Legend: zespół, który odpadł, zostaje w tabeli wyciszony: szary pasek z lewej, delikatne ukośne
                                        // paski w tle, przygaszony tekst, a zamiast strzałki zmiany miejsca ikona wyjścia z kolejką w podpowiedzi.
                                        $outRound = $this->legendsOut[$row['entry_id']] ?? null;
                                        if ($outRound !== null) {
                                            $zoneBar = 'shadow-[inset_4px_0_0_#a1a1aa]';
                                            $zoneClass = 'text-zinc-400 dark:text-zinc-500 bg-[repeating-linear-gradient(135deg,rgba(113,113,122,0.08)_0_6px,transparent_6px_12px)]';
                                        }
                                        $move = $this->tableMoves[$row['entry_id']] ?? 0;
                                        // Tło przyklejonych komórek (miejsce, drużyna): pełne, z barwą wiersza jako warstwą.
                                        $pinTone = $outRound !== null ? 'pin-out' : ($this->highlighted($row['team']->id) ? 'pin-hl' : '');
                                        // Niebieski proporzec (27.12.2026): posiadacz od razu widoczny, wiersz w barwach fany i znaczek przy nazwie.
                                        $pennantRow = !$row['team']->is_bot && \App\Support\Pennant::holds($row['team']);
                                    @endphp
                                    <tr wire:key="row-{{ $row['entry_id'] }}"
                                        class="{{ $zoneClass }} {{ $pennantRow ? 'pennant-row' : '' }} transition-colors hover:bg-black/[.03] dark:hover:bg-white/[.04] [&>td]:border-b [&>td]:border-zinc-200/80 last:[&>td]:border-b-0 dark:[&>td]:border-white/10 {{ $this->highlighted($row['team']->id) ? 'bg-club/10 font-bold' : '' }}">
                                        {{-- Miejsce, a po prawej zmiana po kolejce: zielony trójkąt w górę, czerwony w dół (liczba miejsc w podpowiedzi) --}}
                                        <td class="{{ $zoneBar }} pin-cell {{ $pinTone }} sticky start-0 z-10 {{ $placeWidth }} py-1.5 ps-2 pe-0 text-left tabular-nums text-ui-muted">
                                            <span class="flex items-center gap-0.5">
                                                <span class="{{ $numberWidth }} shrink-0 text-right">{{ $index + 1 }}.</span>
                                                @if ($outRound !== null)
                                                    <span title="{{ __('Knocked out after matchday :number', ['number' => $outRound]) }}" class="flex w-5 text-zinc-400"><x-ui.icon name="arrow-right-start-on-rectangle" variant="micro" class="size-3.5" /></span>
                                                @elseif ($move > 0)
                                                    <span title="{{ __('Up :count places', ['count' => $move]) }}" class="flex w-5 items-center text-[10px] font-semibold text-green-700 dark:text-green-400"><svg class="size-2.5" viewBox="0 0 10 10" aria-hidden="true"><path d="M5 1 9.5 9h-9z" fill="currentColor" /></svg>{{ $move }}</span>
                                                @elseif ($move < 0)
                                                    <span title="{{ __('Down :count places', ['count' => -$move]) }}" class="flex w-5 items-center text-[10px] font-semibold text-red-700 dark:text-red-400"><svg class="size-2.5" viewBox="0 0 10 10" aria-hidden="true"><path d="M5 9 .5 1h9z" fill="currentColor" /></svg>{{ -$move }}</span>
                                                @endif
                                            </span>
                                        </td>
                                        <td class="pin-cell {{ $pinTone }} award-sticky sticky {{ $teamStart }} z-10 max-w-56 px-2 py-1.5 max-md:w-40 max-md:min-w-40 max-md:max-w-40">
                                            {{-- Herb, nazwa (ucinana dopiero, gdy brakuje miejsca) i trofea w jednej linii --}}
                                            <span class="flex min-w-0 items-center gap-1.5">
                                                <x-crest :team="$row['team']" :size="18" :pennant="!$pennantRow" />
                                                <button type="button" wire:click="showTeam({{ $row['team']->id }})" class="min-w-0 truncate text-left hover:text-club hover:underline {{ $row['team']->is_bot ? 'italic' : '' }}"><x-supporter-name :user-id="$row['team']->user_id">{{ $row['team']->name }}</x-supporter-name></button>
                                                @if ($pennantRow)
                                                    {{-- 28.12.2026: sama falująca fana obok nazwy, bez napisu --}}
                                                    <a href="{{ route('pennant') }}" wire:navigate class="pennant-name-flag" title="{{ __('Blue pennant holder') }}" aria-label="{{ __('Blue pennant holder') }}">{!! \App\Support\Pennant::flag(true, true) !!}</a>
                                                @endif
                                                <x-champion-trophies :team="$row['team']" />
                                            </span>
                                        </td>
                                        <td class="px-1.5 py-1.5 text-right tabular-nums">{{ $row['played'] }}</td>
                                        <td class="px-1.5 py-1.5 text-right tabular-nums">{{ $row['won'] }}</td>
                                        <td class="px-1.5 py-1.5 text-right tabular-nums">{{ $row['drawn'] }}</td>
                                        <td class="px-1.5 py-1.5 text-right tabular-nums">{{ $row['lost'] }}</td>
                                        <td class="px-1.5 py-1.5 text-right tabular-nums">{{ $row['for'] }}:{{ $row['against'] }}</td>
                                        <td class="px-1.5 py-1.5 text-right tabular-nums">{{ $row['exact'] }}</td>
                                        <td class="px-1.5 py-1.5 text-right tabular-nums">{{ $row['bonus'] }}</td>
                                        <td class="px-3 py-1.5 text-right font-bold tabular-nums">
                                            @if (($this->liveEntries[$row['entry_id']] ?? true) === false)
                                                <span class="live-dash rounded-md px-1.5" title="{{ __('Can still change') }}">{{ $row['points'] }}</span>
                                            @else
                                                {{ $row['points'] }}
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="10" class="px-3 py-4 text-center text-sm text-ui-muted">{{ __('No team matches the filter.') }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    {{-- Strony tabeli (Liga Legend, podwórkowa): zwarty pager jak przy meczach --}}
                    @if ($tablePageCount > 1)
                        <div class="flex items-center justify-between gap-2 px-1 pt-2">
                            <button type="button" wire:click="shiftTablePage(-1)" @disabled($tablePageNow <= 1)
                                class="flex size-8 items-center justify-center rounded-full bg-black/20 transition hover:bg-black/30 disabled:opacity-30" aria-label="{{ __('Previous') }}">
                                <x-ui.icon name="chevron-left" variant="micro" />
                            </button>
                            <span class="text-xs tabular-nums opacity-85">
                                {{ __('Page :current of :last', ['current' => $tablePageNow, 'last' => $tablePageCount]) }} &middot; {{ trans_choice(':count team|:count teams', $tableFound, ['count' => $tableFound]) }}
                            </span>
                            <button type="button" wire:click="shiftTablePage(1)" @disabled($tablePageNow >= $tablePageCount)
                                class="flex size-8 items-center justify-center rounded-full bg-black/20 transition hover:bg-black/30 disabled:opacity-30" aria-label="{{ __('Next') }}">
                                <x-ui.icon name="chevron-right" variant="micro" />
                            </button>
                        </div>
                    @endif

                    {{-- Stopka w barwach rozgrywek: objaśnienia, legenda stref i „i” z kolejnością w tabeli --}}
                    <footer class="space-y-1.5 px-2 pb-1.5 pt-2.5 text-xs">
                    @if ($this->isLegends || in_array($this->competition->type, [\App\Enums\CompetitionType::League, \App\Enums\CompetitionType::Swiss], true))
                            @if ($this->isLegends)
                                @php
                                    $outCount = count($this->legendsOut);
                                @endphp
                                <p class="flex flex-wrap items-center gap-x-4 gap-y-1 opacity-95">
                                    <span class="flex items-center gap-1"><x-ui.icon name="arrow-right-start-on-rectangle" variant="micro" class="size-3.5" />{{ __('Knocked out (two losses in one matchday)') }}</span>
                                    <span class="font-semibold">{{ __('Still playing: :left of :count', ['left' => $this->table->count() - $outCount, 'count' => $this->table->count()]) }}</span>
                                </p>
                                <p class="italic opacity-85">
                                    {{ __('Every matchday each team plays two duels: 1-2, 2-3 … and the first with the last (matchday 1 from the list, then by the table). Two losses in one matchday knock the team out; its results stay in the table. After matchday 9 the top of the whole table wins.') }}
                                </p>
                            @else
                                {{-- Legenda tylko dla stref, które są w tej lidze: z Ekstraklasy nie ma awansu, z podwórkowej spadku --}}
                                @php
                                    $zoneSizes = \App\Support\Standings::zoneSizes($this->competition);
                                    $hasPromotion = $zoneSizes['up'] > 0;
                                    $hasRelegation = $zoneSizes['down'] > 0;
                                @endphp
                                <p class="flex flex-wrap gap-4 opacity-90">
                                    @if ($this->competition->type === \App\Enums\CompetitionType::League && (int) $this->competition->tier === 1 && !$this->tableBrowsable())
                                        <span class="flex items-center gap-1"><span class="inline-block h-3 w-1 bg-amber-400"></span>{{ __('Champion') }}</span>
                                    @endif
                                    @if ($hasPromotion)
                                        <span class="flex items-center gap-1"><span class="inline-block h-3 w-1 bg-green-500"></span>{{ __('Promotion') }}</span>
                                    @endif
                                    @if ($hasRelegation)
                                        <span class="flex items-center gap-1"><span class="inline-block h-3 w-1 bg-red-500"></span>{{ __('Relegation') }}</span>
                                    @endif
                                @if ($this->finalMoves !== [])
                                        <span>{{ __('Final moves, including swaps for bots') }}</span>
                                    @endif
                                </p>
                            @endif
                    @endif
                        <x-table-criteria-button />
                    </footer>
                </section>
            @endif

            {{-- ============ Puchar Polski: drabinka rundy w kartach meczów ============ --}}
            @if ($this->isCup)
                @php
                    $rounds = \App\Support\CupBracket::ROUNDS;
                    $total = intdiv(\App\Support\CupBracket::seatsInRound($round), 2);
                    $path = $this->cupPath;
                    $myId = $this->myTeamId;
                    $final = $round === $rounds ? $this->matches?->first() : null;
                    // Cztery kolumny tej samej szerokości; półfinał (2 mecze) i finał (1) wyśrodkowane, karty nie rosną.
                    $cupGrid = 'flex flex-wrap justify-center gap-2';
                    $cupCell = 'shrink-0 grow-0';
                    $cupCellStyle = 'width: calc((100% - 1.5rem) / 4); min-width: min(100%, 16rem);';
                @endphp
                <div class="space-y-3">
                    {{-- Pasek rund dla oglądających spoza pucharu i gości (14.12.2026); gracz w pucharze ma go w „Twojej drodze” --}}
                    @if (! $path)
                        @include('partials.stage-strip', [
                            'title' => __('Rounds'),
                            'rounds' => $rounds,
                            'stageLabel' => fn (int $stage) => $stage === $rounds ? __('Final') : '1/' . intdiv(\App\Support\CupBracket::seatsInRound($stage), 2),
                            'stageTitle' => fn (int $stage) => \App\Support\CupBracket::roundName($stage),
                            'stageUrl' => fn (int $stage) => $this->pageUrl($stage),
                            'current' => $round,
                            'colorKey' => $colorKey,
                        ])
                    @endif

                    {{-- Zdobywca pucharu po rozegranym finale --}}
                    @if ($final && $final->winner_entry_id)
                        @php
                            $champion = $final->winner_entry_id === $final->home_entry_id ? $final->home : $final->away;
                        @endphp
                        <div class="lech-banner lech-bar-shadow flex items-center gap-3 rounded-xl px-4 py-3">
                            @if ($cupIcon = \App\Support\HallOfFame::iconUrls()[$this->competition->trophyKey()] ?? null)
                                <img src="{{ $cupIcon }}" alt="{{ __('Trophy') }}" title="{{ __('Trophy') }}" class="size-16 shrink-0 object-contain drop-shadow-lg">
                            @else
                                <x-ui.icon name="trophy" class="size-8 shrink-0 text-amber-300" />
                            @endif
                            <div class="min-w-0">
                                <div class="text-xs uppercase tracking-wide opacity-80">{{ __('Cup winner') }}</div>
                                <button type="button" wire:click="showTeam({{ $champion?->season_team_id ?? 0 }})" class="truncate text-lg font-bold hover:underline {{ $champion?->seasonTeam?->is_bot ? 'italic' : '' }}">{{ $champion?->seasonTeam->name }}</button>
                            </div>
                        </div>
                    @endif

                    {{-- Twoja droga w pucharze (14.12.2026): ten sam pasek co w ligach i Europie (etykieta rundy = cała runda, kafelek = okno pojedynku) --}}
                    @if ($path)
                        @php
                            $pathLabel = fn (int $stage) => match ($stage) {
                                $rounds => __('Final'),
                                default => '1/' . intdiv(\App\Support\CupBracket::seatsInRound($stage), 2),
                            };
                            $lastStage = max(array_keys($path));
                            $lastFx = $path[$lastStage];
                            $myEntryId = $lastFx->home?->season_team_id === $myId ? $lastFx->home_entry_id : $lastFx->away_entry_id;
                            $knockedOut = $lastFx->isPlayed() && $lastFx->winner_entry_id !== $myEntryId;
                            $pathStatus = match (true) {
                                !$lastFx->isPlayed() => __('Still in: :round', ['round' => \App\Support\CupBracket::roundName($lastStage)]),
                                $knockedOut => __('Knocked out: :round', ['round' => \App\Support\CupBracket::roundName($lastStage)]),
                                $lastStage === $rounds => __('Cup winner'),
                                default => __('Through to: :round', ['round' => \App\Support\CupBracket::roundName($lastStage + 1)]),
                            };
                        @endphp
                        @include('partials.my-matches-path', [
                            'title' => __('Your cup path'),
                            'status' => $pathStatus,
                            'rounds' => $rounds,
                            'perRound' => 1,
                            'knockout' => true,
                            'path' => array_map(fn ($fx) => [$fx], $path),
                            'entryId' => $myEntryId,
                            'eliminated' => $knockedOut ? $lastStage : null,
                            'stageLabel' => $pathLabel,
                            'stageUrl' => fn (int $stage) => $this->pageUrl($stage),
                            'current' => $round,
                            'colorKey' => $colorKey,
                            'competitionName' => $this->competition->name ?: $this->competition->type->label(),
                            'teamName' => \App\Models\SeasonTeam::find($myId)?->name ?? '',
                        ])
                    @endif
                    <x-ui.card data-share-target class="space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <x-ui.heading>{{ \App\Support\CupBracket::roundName($round) }}</x-ui.heading>
                            <div class="flex items-center gap-2">
                                <x-ui.text class="text-xs tabular-nums">
                                    {{ __(':played of :total matches played', ['played' => $this->cupPlayed, 'total' => $total]) }}
                                </x-ui.text>
                                <x-share-image :title="\App\Support\CupBracket::roundName($round).' · '.($this->competition->name ?: $this->competition->type->label())" class="text-ui-muted" />
                            </div>
                        </div>
                        {{-- Pasek postępu rundy --}}
                        <div class="h-1.5 overflow-hidden rounded-full bg-ui-raised">
                            <div class="h-full rounded-full bg-lech-600" style="width: {{ $total ? round($this->cupPlayed / $total * 100) : 0 }}%"></div>
                        </div>

                        @if ($this->matches && $this->matches->isNotEmpty())
                            <div class="{{ $cupGrid }}">
                                @foreach ($this->matches as $fixture)
                                    <div class="{{ $cupCell }}" style="{{ $cupCellStyle }}" wire:key="cup-cell-{{ $fixture->id }}">
                                        @include('partials.cup-fixture-card', [
                                            'fixture' => $fixture,
                                            'mine' => $this->highlighted($fixture->home?->season_team_id) || $this->highlighted($fixture->away?->season_team_id),
                                        ])
                                    </div>
                                @endforeach
                            </div>

                            @if ($this->matches->hasPages())
                                <div class="flex items-center justify-between gap-2 pt-1">
                                    <x-ui.btn size="sm" variant="ghost" icon="chevron-left"
                                        wire:click="previousPage('matchesPage')" :disabled="$this->matches->onFirstPage()" />
                                    <x-ui.text class="text-xs tabular-nums">
                                        {{ __('Page :current of :last', ['current' => $this->matches->currentPage(), 'last' => $this->matches->lastPage()]) }}
                                    </x-ui.text>
                                    <x-ui.btn size="sm" variant="ghost" icon="chevron-right"
                                        wire:click="nextPage('matchesPage')" :disabled="!$this->matches->hasMorePages()" />
                                </div>
                            @endif
                        @else
                            <x-ui.text>{{ __('No matches yet.') }}</x-ui.text>
                        @endif
                    </x-ui.card>

                    {{-- Objaśnienia kursywą pod drabinką i legenda kolorów --}}
                    <div class="space-y-1 px-1 text-xs italic text-ui-muted">
                        <p>
                            {{ __('The favourite plays on the left and the winner takes the better seed of the pair. A draw goes to the team whose fielded players have more experience in the club, then to the team whose tip was saved first (every save gets its own number; bots and missing tips come last, then the higher seed), shown as “after penalties”.') }}
                            {{ __('The number next to the team is its seed in this round.') }}
                        </p>
                        <p class="flex flex-wrap gap-4 not-italic">
                            {{-- Legenda w barwach karty: przechodzi = kafelek wyniku w kolorze akcentu, odpada = przygaszony, swój mecz = bursztynowa ramka --}}
                            <span class="flex items-center gap-1.5" style="{{ \App\Support\CompetitionColors::style('cup') }}">
                                <span class="inline-block h-3.5 w-5 rounded-sm" style="border: 2px solid var(--c-accent); background-image: linear-gradient(140deg, var(--c-bg2), var(--c-bg1))"></span>{{ __('Goes through') }}
                            </span>
                            <span class="flex items-center gap-1.5" style="{{ \App\Support\CompetitionColors::style('cup') }}">
                                <span class="inline-block h-3.5 w-5 rounded-sm opacity-50" style="background-image: linear-gradient(140deg, var(--c-bg1), var(--c-bg2))"></span>{{ __('Eliminated') }}
                            </span>
                            <span class="flex items-center gap-1.5"><span class="inline-block h-3.5 w-5 rounded-sm ring-2 ring-amber-400"></span>{{ __('Your match') }}</span>
                        </p>
                    </div>
                </div>
            @endif

            {{-- ============ Puchary europejskie: grupy A-D, potem faza pucharowa ============ --}}
            @if ($this->isEuropean)
                @include('partials.european-results', ['round' => $round])
            @endif

            {{-- ============ Mecze kolejki (ligi, podwórkowa, Liga Legend) ============ --}}
            {{-- Karta w barwach rozgrywek jak stopka grupy pucharów europejskich: wynik w wyróżnionym kafelku na środku. --}}
            {{-- Obok tabeli ta sama wysokość co tabela: mecze rozkładają się równo na całą kolumnę (lg:self-stretch, siatka o stałej liczbie wierszy) --}}
            @if (!$this->isCup && !$this->isEuropean)
                <section data-share-target class="flex flex-col gap-1.5 self-start overflow-hidden rounded-2xl p-2 shadow-md {{ $this->hasTable ? 'lg:self-stretch' : '' }}"
                    style="{{ \App\Support\CompetitionColors::style($colorKey) }} background-image: repeating-linear-gradient(115deg, rgb(255 255 255 / 0.05) 0 14px, transparent 14px 28px), linear-gradient(140deg, var(--c-bg1), var(--c-bg2)); color: var(--c-ink); border: 2px solid var(--c-accent);">
                    <header class="flex items-center justify-between gap-2 px-1 pb-1">
                        <h3 class="text-sm font-semibold uppercase tracking-wider">{{ __('Matchday :number', ['number' => $round]) }}</h3>
                        <div class="flex items-center gap-2">
                            @if ($this->matches && $this->matches->total() > 0)
                                <span class="comp-accent text-[11px] font-bold tabular-nums">{{ trans_choice(':count match|:count matches', $this->matches->total(), ['count' => $this->matches->total()]) }}</span>
                            @endif
                            <x-share-image :title="__('Matchday :number', ['number' => $round]).' · '.($this->competition->name ?: $this->competition->type->label())" />
                        </div>
                    </header>

                    @if ($this->matches && $this->matches->isNotEmpty())
                        {{-- Obok tabeli wiersze dzielą wysokość na stałą liczbę miejsc (pełna strona), więc na ostatniej, niepełnej stronie
                             mecze mają tę samą wysokość co na pełnej i trzymają się góry zamiast rozciągać się na całą kolumnę. --}}
                        <div class="flex flex-col gap-1.5 {{ $this->hasTable ? 'lg:grid lg:flex-1' : '' }}"
                            @if ($this->hasTable) style="grid-template-rows: repeat({{ $this->matches->hasPages() ? $this->matches->perPage() : $this->matches->count() }}, 1fr);" @endif>
                        @foreach ($this->matches as $fixture)
                            @php
                                $mine = $this->highlighted($fixture->home?->season_team_id) || $this->highlighted($fixture->away?->season_team_id);
                                $homeWon = $fixture->isPlayed() && $fixture->home_goals > $fixture->away_goals;
                                $awayWon = $fixture->isPlayed() && $fixture->away_goals > $fixture->home_goals;
                            @endphp
                            <button type="button" wire:click="showFixture({{ $fixture->id }})" title="{{ __('Match details') }}" wire:key="fx-{{ $fixture->id }}"
                                class="{{ $mine ? 'ring-2 ring-amber-400' : '' }} {{ \App\Support\Pennant::stakeClass($fixture->id) }} grid w-full grid-cols-[1fr_auto_1fr] items-center gap-2 rounded-lg bg-black/20 px-2 py-1.5 text-sm transition hover:bg-black/30">
                                <span class="flex min-w-0 items-center justify-end gap-1 {{ $homeWon ? 'font-bold' : 'opacity-85' }}"><x-champion-trophies :team="$fixture->home?->seasonTeam" :size="14" /><span class="truncate {{ $fixture->home?->seasonTeam?->is_bot ? 'italic' : '' }}">{{ $fixture->home?->seasonTeam->name ?? __('Seat :number', ['number' => $fixture->home_seat]) }}</span>@if ($fixture->home?->seasonTeam)<x-crest :team="$fixture->home->seasonTeam" :size="18" />@endif</span>
                                @if ($fixture->isPlayed())
                                    <span class="comp-badge {{ $fixture->is_live ? 'live-dash' : '' }} min-w-14 rounded-md px-2 py-0.5 text-center text-base font-black tabular-nums shadow" @if ($fixture->is_live) title="{{ __('Live: can still change') }}" @endif>{{ $fixture->home_goals }}:{{ $fixture->away_goals }}</span>
                                @else
                                    <span class="min-w-14 rounded-md border border-dashed border-current px-2 py-0.5 text-center text-base font-bold tabular-nums opacity-60">–:–</span>
                                @endif
                                <span class="flex min-w-0 items-center gap-1 text-left {{ $awayWon ? 'font-bold' : 'opacity-85' }}">
                                    @if ($fixture->away)
                                        {{-- Herb przy nazwie (2.4.132): jak w pucharach europejskich; z panelu daje też oznaczenie gracza na X (App\Support\XAccounts). --}}
                                        <x-crest :team="$fixture->away->seasonTeam" :size="18" />
                                        <span class="truncate {{ $fixture->away->seasonTeam->is_bot ? 'italic' : '' }}">{{ $fixture->away->seasonTeam->name }}</span>
                                        <x-champion-trophies :team="$fixture->away->seasonTeam" :size="14" />
                                    @elseif ($fixture->away_seat)
                                        {{ __('Seat :number', ['number' => $fixture->away_seat]) }}
                                    @else
                                        <span class="italic">{{ \App\Models\Fixture::virtualOpponent() }}</span>
                                    @endif
                                </span>
                            </button>
                        @endforeach
                        </div>

                        @if ($this->matches->hasPages())
                            {{-- Własny, zwarty pager: domyślne linki Laravela nie mieszczą się w wąskiej kolumnie. --}}
                            <div class="flex items-center justify-between gap-2 px-1 pt-1">
                                <button type="button" wire:click="previousPage('matchesPage')" @disabled($this->matches->onFirstPage())
                                    class="flex size-8 items-center justify-center rounded-full bg-black/20 transition hover:bg-black/30 disabled:opacity-30" aria-label="{{ __('Previous') }}">
                                    <x-ui.icon name="chevron-left" variant="micro" />
                                </button>
                                <span class="text-xs tabular-nums opacity-85">
                                    {{ __('Page :current of :last', ['current' => $this->matches->currentPage(), 'last' => $this->matches->lastPage()]) }}
                                </span>
                                <button type="button" wire:click="nextPage('matchesPage')" @disabled(!$this->matches->hasMorePages())
                                    class="flex size-8 items-center justify-center rounded-full bg-black/20 transition hover:bg-black/30 disabled:opacity-30" aria-label="{{ __('Next') }}">
                                    <x-ui.icon name="chevron-right" variant="micro" />
                                </button>
                            </div>
                        @endif
                    @else
                        <div class="px-1 text-sm opacity-80">{{ __('No matches yet.') }}</div>
                    @endif
                </section>
            @endif
        </div>

        @include('partials.results-stats', ['colorKey' => $colorKey, 'round' => $round])
        @endif
    @endif

    @include('partials.results-modals')
    <x-ui.sheet name="live-duel" wide>
        @if ($duel = $this->liveDuel)
            @include('partials.live-duel', ['duel' => $duel, 'live' => $this->live])
            {{-- Pełny podgląd: każdy zawodnik i każde pytanie obu stron, szanse na zwycięstwo i wykres (App\Support\LiveTeam) --}}
            <x-ui.btn variant="primary" icon="arrow-long-right" class="mt-4 w-full" :href="route('live-duel', $this->liveFixtureId)" wire:navigate>{{ __('Full duel view: players, questions and chances') }}</x-ui.btn>
        @endif
    </x-ui.sheet>
    <x-table-criteria />
</div>
