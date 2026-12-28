<?php

use App\Actions\Tips\SaveTip;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\Tip;
use App\Support\Players;
use App\Support\TipRules;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Typowanie gracza: wynik meczu Lecha (jeden typ na wszystkie rozgrywki) i desygnowanie zawodników
 * (pages::home.designation-panels). Zapis możliwy do godziny pierwszego gwizdka.
 * Uwaga: nie nazywaj własności "slots" ani "rows" – Livewire rezerwuje część nazw.
 */
new #[Layout('layouts::public')] class extends Component {
    public int $number = 0;

    /** Zakładka: tip (typowanie), competitions (rozgrywki), stats (statystyki), club (mój klub), history (historia), scalps (moje skalpy), blacklist (czarna lista). */
    public string $tab = 'tip';

    /** Zakładki w adresie po polsku: /tips/kolejka-3/statystyki (typowanie bez części zakładki). */
    private const TAB_SLUGS = [
        'tip' => 'typ', 'competitions' => 'rozgrywki',
        'stats' => 'statystyki', 'club' => 'moja-kadra', 'history' => 'historia', 'scalps' => 'skalpy', 'blacklist' => 'czarna-lista',
    ];

    /** Wpisany wynik (teksty, bo pole formularza może być puste). */
    public string $lech = '';
    public string $opponent = '';

    /** Krok kreatora typowania (wygląd 2.0): score (wynik), players (rozgrywki: skład i pytania). */
    public string $step = 'score';

    /** Wybrane rozgrywki (score_set): do nich trafiają zawodnicy i odpowiedzi na pytania; pusty = pierwsze z rozgrywek gracza. */
    public string $questionSet = '';

    /** Rozgrywki w pasku „Twoje mecze” (id rozgrywek); 0 = pierwsze z rozgrywek gracza (liga). */
    public int $pathCompetition = 0;

    /** Godzina ostatniego automatycznego zapisu (do napisu „Zapisano” w pasku na dole). */
    public string $savedTime = '';

    /** Przyjazny adres albo stary z parametrami (?matchday=3&tab=stats), np. z zapisanych linków. */
    public function mount(?string $matchday_slug = null, ?string $tab_slug = null): void
    {
        $this->number = (int) str_replace('kolejka-', '', $matchday_slug ?? (string) request()->query('matchday', '0'));
        $tab = $tab_slug !== null ? array_search($tab_slug, self::TAB_SLUGS, true) : request()->query('tab', 'tip');
        $this->tab = is_string($tab) && isset(self::TAB_SLUGS[$tab]) ? $tab : 'tip';

        if ($this->number < 1 || !$this->matchdays->firstWhere('number', $this->number)) {
            // Domyślnie pierwsza kolejka, na którą można jeszcze typować; w razie braku pierwsza.
            $open = $this->matchdays->first(fn($m) => $m->isOpenForTips());
            $this->number = $open?->number ?? ($this->matchdays->first()?->number ?? 0);
        }

        $this->loadTip();
    }

    public function render(): View
    {
        return $this->view()->title(\App\Support\ClubText::game());
    }

    /** Adres bieżącej kolejki i zakładki. */
    private function pageUrl(): string
    {
        $params = ['matchday_slug' => 'kolejka-'.$this->number];

        if ($this->tab !== 'tip') {
            $params['tab_slug'] = self::TAB_SLUGS[$this->tab] ?? 'typ';
        }

        return $this->number > 0 ? route('tips', $params) : route('tips');
    }

    /** Podmienia adres w pasku przeglądarki bez przeładowania strony. */
    private function syncUrl(): void
    {
        $this->js('history.replaceState(history.state, "", '.json_encode($this->pageUrl()).')');
    }

    /** Rozgrywki wybrane w pasku „Twoje mecze”: te same rozgrywki w kafelkach, składzie i pytaniach (jeśli gracz w nich gra). */
    public function updatedPathCompetition(): void
    {
        unset($this->myPath);

        $entry = collect($this->myEntries)->firstWhere('competition_id', $this->pathCompetition);
        $set = $entry ? $entry['type']->scoreSet()->value : null;

        if ($set !== null && isset($this->questionSets[$set]) && $this->questionSet !== $set) {
            $this->pickSet($set);
        }
    }

    /** Pasek „Twoje mecze” idzie za wybranymi rozgrywkami (kafelek, odcinek składu): mecze z tych rozgrywek. */
    private function followSet(string $set): void
    {
        $entry = collect($this->myEntries)->first(fn ($e) => $e['type']->scoreSet()->value === $set);

        if ($entry && (int) $entry['competition_id'] !== $this->pathCompetition) {
            $this->pathCompetition = (int) $entry['competition_id'];
            unset($this->myPath);
        }
    }

    public function updatedTab(): void
    {
        $this->syncUrl();
    }

    /** Tablica typu właśnie odkryta kafelkiem „Wytypuj wynik” (jednorazowy efekt odkrycia). */
    public bool $revealed = false;

    /**
     * Kafelek „Wytypuj wynik” (decyzja z 26.11.2026): samo wejście na stronę niczego nie zapisuje, gracz bez typu
     * widzi kafelek, a dopiero jego kliknięcie zapisuje 0:0 do dalszej zmiany przyciskami.
     */
    public function startTip(): void
    {
        if (!$this->canPlay || !$this->isOpen || $this->tip !== null || !$this->matchday?->isReady()) {
            return;
        }

        $this->lech = '0';
        $this->opponent = '0';
        $this->autosave();

        if ($this->tip !== null) {
            $this->revealed = true;
            $this->dispatch('tip-revealed');
        }
    }

    public function updatedNumber(): void
    {
        $this->revealed = false;
        $this->syncUrl();

        unset($this->matchday, $this->tip, $this->isOpen, $this->scores, $this->fanTips, $this->setStatus, $this->questions, $this->allQuestions, $this->myAnswers, $this->questionSets);
        $this->loadTip();

        // Panel rywali po prawej pokazuje tę samą kolejkę.
        $this->dispatch('matchday-selected', number: $this->number);
    }

    /** Wczytuje zapisany typ gracza do pól formularza. */
    private function loadTip(): void
    {
        $this->lech = '';
        $this->opponent = '';
        $this->savedTime = '';

        $matchday = $this->matchday;

        if (!$matchday) {
            return;
        }

        $tip = Tip::where('matchday_id', $matchday->id)->where('user_id', auth()->id())->first();

        if ($tip) {
            $this->lech = (string) $tip->lech_goals;
            $this->opponent = (string) $tip->opponent_goals;
        }
    }

    /* ==================================================================
     | DANE
     * ================================================================*/

    #[Computed]
    public function season(): ?Season
    {
        return Season::current();
    }

    /** Czy to konto w ogóle może grać w tym sezonie (rola, brak bana, jest na liście)? */
    #[Computed]
    public function canPlay(): bool
    {
        $user = auth()->user();

        return $this->season
            && Players::canPlay($user)
            && SeasonTeam::where('season_id', $this->season->id)->where('user_id', $user->id)->exists();
    }

    #[Computed]
    public function matchdays()
    {
        return $this->season
            ? Matchday::where('season_id', $this->season->id)->orderBy('number')->get()
            : collect();
    }

    /**
     * Kafelki kolejek: liczba typów graczy i odsetek trafionych rozstrzygnięć (po wyniku) dla każdej kolejki sezonu.
     *
     * @return array<int, array{tips: int, outcome: int|null}>
     */
    #[Computed]
    public function matchdayTipStats(): array
    {
        if (!$this->season) {
            return [];
        }

        $rows = Tip::query()
            ->join('matchdays', 'matchdays.id', '=', 'tips.matchday_id')
            ->where('matchdays.season_id', $this->season->id)
            ->groupBy('tips.matchday_id')
            ->selectRaw('tips.matchday_id, COUNT(*) AS tips_count, SUM(CASE
                WHEN tips.lech_goals > tips.opponent_goals AND matchdays.lech_goals > matchdays.opponent_goals THEN 1
                WHEN tips.lech_goals = tips.opponent_goals AND matchdays.lech_goals = matchdays.opponent_goals THEN 1
                WHEN tips.lech_goals < tips.opponent_goals AND matchdays.lech_goals < matchdays.opponent_goals THEN 1
                ELSE 0 END) AS outcome_hits')
            ->toBase()
            ->get();

        $stats = [];
        foreach ($rows as $row) {
            $stats[(int) $row->matchday_id] = ['tips' => (int) $row->tips_count, 'hits' => (int) $row->outcome_hits];
        }

        $out = [];
        foreach ($this->matchdays as $matchday) {
            $count = $stats[$matchday->id]['tips'] ?? 0;
            $played = $matchday->status === \App\Enums\MatchdayStatus::Played && $matchday->lech_goals !== null;
            $out[$matchday->id] = [
                'tips' => $count,
                'outcome' => $played && $count > 0 ? (int) round(100 * ($stats[$matchday->id]['hits'] ?? 0) / $count) : null,
            ];
        }

        return $out;
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        return $this->matchdays->firstWhere('number', $this->number);
    }

    #[Computed]
    public function isOpen(): bool
    {
        return $this->matchday?->isOpenForTips() ?? false;
    }

    #[Computed]
    public function tip(): ?Tip
    {
        return $this->matchday
            ? Tip::where('matchday_id', $this->matchday->id)->where('user_id', auth()->id())->first()
            : null;
    }

    /* Zakładki ze statystykami (App\Support\PlayerStats). */

    /** Sezon zakładek ze statystykami: aktywny, a bez niego ostatni zakończony (zakładki są widoczne także między sezonami). */
    #[Computed]
    public function statsSeason(): ?Season
    {
        return $this->season ?? Season::where('status', \App\Enums\SeasonStatus::Finished->value)->orderByDesc('number')->first();
    }

    #[Computed]
    public function myCompetitions(): array
    {
        return $this->statsSeason ? \App\Support\PlayerStats::competitions(auth()->user(), $this->statsSeason) : [];
    }

    /** Zawodnicy klubu gracza z dorobkiem (zakładka „Mój klub”, Support\ClubStats). */
    #[Computed]
    public function myClub(): array
    {
        return \App\Support\ClubStats::players(auth()->id(), null, $this->statsSeason?->id);
    }

    #[Computed]
    public function myStats(): array
    {
        return $this->statsSeason ? \App\Support\PlayerStats::season(auth()->user(), $this->statsSeason) : [];
    }

    /** Ciekawostki: ulubione typy, najlepszy sezon, a dla premium typy w rozgrywkach. */
    #[Computed]
    public function myExtras(): array
    {
        $premium = \App\Support\Premium::isActive(auth()->user());

        return [
            'favourites' => \App\Support\PlayerStats::favourites(auth()->user()),
            'best_season' => \App\Support\PlayerStats::bestSeason(auth()->user()),
            'competitions' => $premium && $this->statsSeason ? \App\Support\PlayerStats::competitionFavourites($this->statsSeason) : [],
        ];
    }

    #[Computed]
    public function myHistory(): array
    {
        return \App\Support\PlayerStats::history(auth()->user());
    }

    public function openMatchday(int $number): void
    {
        $this->tab = 'tip';
        $this->number = $number;
        $this->updatedNumber();
    }

    /** Moje skalpy (premium): gracze z gorszym bilansem bezpośrednim, od najwyżej w rankingu. */
    #[Computed]
    public function myScalps(): array
    {
        return \App\Support\Premium::isActive(auth()->user()) ? \App\Support\PlayerStats::scalps(auth()->user()) : [];
    }

    /**
     * Rozgrywki gracza w bieżącym sezonie (Support\PlayerStats::competitions): nazwa, typ, etap albo miejsce,
     * odpadnięcie, barwy. Do kafelków „Twoje rozgrywki” i wyboru paska meczów.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function myEntries(): array
    {
        return $this->season && auth()->check() ? array_values(\App\Support\PlayerStats::competitions(auth()->user(), $this->season)) : [];
    }

    /**
     * „Twoje mecze” pod paskiem kolejek: mecze zespołu gracza w wybranych rozgrywkach (domyślnie pierwsze, czyli liga),
     * po kolejkach, w formacie partials/my-matches-path (Liga Legend: dwa mecze w kolejce).
     *
     * @return array{entry: array<string, mixed>, path: array<int, list<\App\Models\Fixture>>}|null
     */
    #[Computed]
    public function myPath(): ?array
    {
        $entries = collect($this->myEntries);
        $entry = $entries->firstWhere('competition_id', $this->pathCompetition) ?? $entries->first();

        if (!$entry) {
            return null;
        }

        // Te same mecze, które pobrały kafelki rozgrywek (PlayerStats::entryFixtures, raz na żądanie, 28.12.2026).
        $all = \App\Support\PlayerStats::entryFixtures($entries->pluck('competition_id')->all(), $entries->pluck('entry_id')->all());
        $path = [];
        foreach ($all as $fixture) {
            if ((int) $fixture->competition_id === (int) $entry['competition_id']
                && ((int) $fixture->home_entry_id === (int) $entry['entry_id'] || (int) $fixture->away_entry_id === (int) $entry['entry_id'])) {
                $path[$fixture->round][] = $fixture;
            }
        }

        return ['entry' => $entry, 'path' => $path];
    }

    /** Czarna lista (premium): rywale, z którymi gracz ma ujemny bilans bezpośredni. */
    #[Computed]
    public function myBlacklist(): array
    {
        return \App\Support\Premium::isActive(auth()->user()) ? \App\Support\PlayerStats::scalps(auth()->user(), blacklist: true) : [];
    }

    /** Czy gracz ma aktywne premium (statystyki typów innych graczy). */
    #[Computed]
    public function premium(): bool
    {
        return \App\Support\Premium::isActive(auth()->user());
    }

    /**
     * Jak typują kibice (25.12.2026) dla każdego: rozkład typów, a po zapisaniu typu także „Twój typ” i najczęstszy wynik
     * (RivalPages::crowdFor; premium widzi go zawsze). Null bez kolejki albo bez rywala, a przy wyłączonym module
     * „Jak typują kibice” także bez premium (jak przed 25.12.2026).
     */
    #[Computed]
    public function fanTips(): ?array
    {
        if (! $this->matchday || blank($this->matchday->opponent)) {
            return null;
        }
        if (! $this->premium && ! \App\Support\Modules::enabled(\App\Support\Modules::FAN_TIPS)) {
            return null;
        }

        return \App\Support\RivalPages::crowdFor($this->matchday, $this->tip, $this->premium);
    }

    /** Rozliczenie kolejki po wpisaniu wyniku: typ rozgrywek (score_set) => TeamScore. */
    #[Computed]
    public function scores()
    {
        if (!$this->matchday || $this->matchday->status !== \App\Enums\MatchdayStatus::Played) {
            return collect();
        }

        // Rozliczenie gracza z tej kolejki (gdy wtedy grał za niego bot, nic nie pokazujemy, Ownership).
        return TeamScore::where('matchday_id', $this->matchday->id)->where('user_id', auth()->id())->get()
            ->keyBy(fn($score) => $score->score_set->value);
    }

    /** Kafelki rozgrywek pokazują liczbę wystawionych, więc po każdej zmianie składu liczymy stan od nowa. */
    #[On('designation-changed')]
    public function refreshSetStatus(): void
    {
        // Asystent typowania odpowiada też na pytania, więc odświeżamy odpowiedzi.
        unset($this->setStatus, $this->myAnswers, $this->previousAnswers);
    }

    /**
     * Stan każdych rozgrywek gracza (kafelki „Twoje rozgrywki”): barwy, wystawieni zawodnicy i pytania zestawu
     * (stan każdego pytania: attack / defense = odpowiedź z bonusem ataku / obrony, null = pominięte).
     *
     * 18.11.2026: suma doświadczenia wystawionych w klubie gracza; 18.12.2026: średnia kresek baterii w chwili gwizdka (kondycja).
     *
     * @return list<array{set: string, label: string, style: string, players: list<string>, max: int, experience: float, fitness: float|null, questions: list<string|null>, summary: array{answered: int, attack: int, defense: int}}>
     */
    #[Computed]
    public function setStatus(): array
    {
        if (!$this->matchday) {
            return [];
        }

        $picks = \App\Support\Squad::picks(auth()->id(), null, $this->matchday);
        $names = \App\Models\LechPlayer::whereIn('id', collect($picks)->flatten()->all())->pluck('name', 'id');
        $answers = $this->myAnswers;
        $questions = $this->allQuestions->groupBy('score_set');
        $max = (int) \App\Support\Designation::value('max_players');
        $experience = \App\Support\Squad::clubExperience((int) auth()->id(), null);
        $locks = \App\Support\Squad::locks(auth()->id(), null, $this->matchday);
        $matchday = $this->matchday;
        $bars = fn ($id) => max(0, \App\Support\Squad::barsAtKickoff($locks[$id] ?? null, $matchday));

        return collect($this->questionSets)->map(function (array $set, string $value) use ($picks, $names, $answers, $questions, $max, $experience, $bars) {
            $mine = $answers->get($value, collect());
            $ids = collect($picks[$value] ?? []);

            return [
                'set' => $value,
                'label' => $set['label'],
                'style' => $set['style'],
                'players' => $ids->map(fn ($id) => (string) ($names[$id] ?? '?'))->values()->all(),
                'max' => $max,
                'experience' => (float) $ids->sum(fn ($id) => (float) ($experience[$id] ?? 0)),
                'fitness' => $ids->isEmpty() ? null : round((float) $ids->avg($bars), 1),
                'questions' => $questions->get($value, collect())->map(fn ($q) => $mine->get($q->id)?->side)->values()->all(),
                'summary' => \App\Support\Questions::summary($mine),
            ];
        })->values()->all();
    }

    /**
     * Typy rozgrywek gracza do pytań: score_set => nazwa i barwy karty (jak w wyborze składu).
     *
     * @return array<string, array{label: string, style: string}>
     */
    #[Computed]
    public function questionSets(): array
    {
        if (!$this->matchday || !auth()->check()) {
            return [];
        }

        $colors = \App\Support\PlayerCompetitions::colors(auth()->id(), $this->matchday->season_id);
        $friendlies = $this->friendlies;

        return collect(\App\Support\PlayerCompetitions::types(auth()->id(), $this->matchday->season_id, $this->matchday->number))
            ->mapWithKeys(fn ($set) => [$set->value => in_array($set->value, $this->waitingFriendlies, true) && ! $friendlies->has($set->value) ? [
                // Pewne miejsce w puli sparingów, rywal jeszcze nieznany (Friendlies::reservedInRound).
                'label' => \App\Support\Friendlies::waitingLabel(),
                'style' => \App\Support\CompetitionColors::style(\App\Support\Friendlies::COLORS),
            ] : ($friendlies->has($set->value) ? [
                // Sparing w wolnym typie rozgrywek: własna nazwa i stonowane barwy.
                'label' => \App\Support\Friendlies::label($friendlies[$set->value], (int) auth()->id()),
                'style' => \App\Support\CompetitionColors::style(\App\Support\Friendlies::COLORS),
            ] : [
                'label' => $set->scoreSetLabel(),
                'style' => \App\Support\CompetitionColors::style($colors[$set->value] ?? 'league_1'),
            ])])->all();
    }

    /**
     * Pewne miejsca gracza z puli sparingów bez rywala (13.12.2026): typy rozgrywek z kartą „Sparing · rywal wkrótce”.
     *
     * @return list<string>
     */
    #[Computed]
    public function waitingFriendlies(): array
    {
        return $this->matchday && auth()->check()
            ? \App\Support\Friendlies::reservedInRound((int) auth()->id(), $this->matchday->season_id, $this->matchday->number)
            : [];
    }

    /** Czy typ rozgrywek to sparing (przyjęty albo pewne miejsce w puli): bez pytań. */
    public function isFriendlySet(string $set): bool
    {
        return $this->friendlies->has($set) || in_array($set, $this->waitingFriendlies, true);
    }

    /**
     * Przyjęte sparingi gracza w tej kolejce (App\Support\Friendlies): typ rozgrywek => sparing.
     *
     * @return \Illuminate\Support\Collection<string, \App\Models\Friendly>
     */
    #[Computed]
    public function friendlies(): \Illuminate\Support\Collection
    {
        return $this->matchday && auth()->check()
            ? \App\Support\Friendlies::acceptedIn((int) auth()->id(), $this->matchday)
            : collect();
    }

    /** Miejsce gracza w tabeli sparingów sezonu (Friendlies::ranking), null: jeszcze bez sparingu w tabeli. */
    #[Computed]
    public function friendlyPlace(): ?int
    {
        if (! $this->season || ! auth()->check() || $this->friendlies->isEmpty()) {
            return null;
        }
        foreach (\App\Support\Friendlies::ranking($this->season->id, null) as $i => $row) {
            if ($row['user']->id === (int) auth()->id()) {
                return $i + 1;
            }
        }

        return null;
    }

    /**
     * Kafelki „Twoje rozgrywki”: rozgrywki sezonu i sparing (osobny kafelek w swoim wolnym typie).
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function competitionTiles(): array
    {
        // Sparingi: typ rozgrywek => kafelek (pewne miejsce z puli bez rywala albo umówiony sparing).
        $friendlyTiles = [];
        foreach ($this->waitingFriendlies as $set) {
            if (! $this->friendlies->has($set)) {
                $friendlyTiles[$set] = [
                    'name' => \App\Support\Friendlies::waitingLabel(),
                    'type' => \App\Enums\CompetitionType::from($set),
                    'competition_id' => 'friendly-soon-'.$set,
                    'trophy' => \App\Support\Friendlies::COLORS,
                    'status' => __('The pool assigns a rival 3 hours before kick-off. If no pair is left, the slot stays free and you can find a rival yourself. Set your squad now.'),
                    'friendly' => true,
                ];
            }
        }
        foreach ($this->friendlies as $set => $friendly) {
            $friendlyTiles[$set] = [
                'name' => \App\Support\Friendlies::label($friendly, (int) auth()->id()),
                'type' => \App\Enums\CompetitionType::from($set),
                'competition_id' => 'friendly-'.$friendly->id,
                'trophy' => \App\Support\Friendlies::COLORS,
                // Miejsce w tabeli sparingów (28.12.2026, zamiast „tylko do bilansu”: sparingi mają swoją tabelę).
                'status' => $this->friendlyPlace !== null
                    ? __('Friendlies table: :place. place', ['place' => $this->friendlyPlace])
                    : __('Friendlies table: no match yet'),
                'friendly' => true,
            ];
        }

        // Wolne miejsca bez sparingu (16.12.2026, MolaQ): wyszarzony kafelek z przyciskiem „Umów sparing”
        // (dołącza do puli, więc miejsce od razu staje się kartą „Sparing · rywal wkrótce”). Tylko w kolejce sparingów.
        $openSets = $this->freeFriendlySets;
        $freeTile = fn (string $set, ?string $name) => [
            'name' => $name ?? \App\Enums\CompetitionType::from($set)->label(),
            'type' => \App\Enums\CompetitionType::from($set),
            'competition_id' => 'friendly-free-'.$set,
            'trophy' => \App\Support\Friendlies::COLORS,
            'status' => $name !== null ? __('You are out. Play a friendly in this slot instead.') : __('Free slot: you can play a friendly here.'),
            'free' => true,
        ];

        // Rozgrywki, z których gracz już odpadł: w tym miejscu sparing w tym samym typie rozgrywek, a gdy go nie ma,
        // wolne miejsce na sparing (albo nic poza kolejką sparingów). Liga Legend po odpadnięciu też znika z kolejki.
        $number = $this->matchday?->number;
        $tiles = [];
        foreach ($this->myEntries as $entry) {
            $set = $entry['type']->scoreSet()->value;
            $out = ($entry['eliminated_round'] !== null && $number !== null && $entry['eliminated_round'] < $number) || isset($friendlyTiles[$set]);
            if (! $out) {
                $tiles[] = $entry;

                continue;
            }
            if (isset($friendlyTiles[$set])) {
                $tiles[] = $friendlyTiles[$set];
                unset($friendlyTiles[$set]);
            } elseif (in_array($set, $openSets, true)) {
                $tiles[] = $freeTile($set, $entry['name']);
                $openSets = array_values(array_diff($openSets, [$set]));
            }
        }
        foreach ($openSets as $set) {
            if (! isset($friendlyTiles[$set])) {
                $friendlyTiles[$set] = $freeTile($set, null);
            }
        }

        return [...$tiles, ...array_values($friendlyTiles)];
    }

    /**
     * Wolne typy rozgrywek gracza bez sparingu w tej kolejce (16.12.2026): tylko gdy to kolejka sparingów i typowanie
     * jest otwarte. Miejsca z puli (czekające na rywala) mają już swoje karty.
     *
     * @return list<string>
     */
    #[Computed]
    public function freeFriendlySets(): array
    {
        // Sparingi na każdą opublikowaną, otwartą kolejkę sezonu (28.12.2026), nie tylko na najbliższą.
        if (! auth()->check() || ! \App\Support\Friendlies::arrangeable($this->matchday)) {
            return [];
        }

        return array_values(array_diff(\App\Support\Friendlies::openSets((int) auth()->id(), $this->matchday), $this->waitingFriendlies));
    }

    /** „Umów sparing” na wolnym kafelku: dołącza do puli, więc wolne miejsca od razu są pewnymi sparingami. */
    public function joinFriendlyPool(): void
    {
        $user = auth()->user();
        if (! $user || ! \App\Support\Friendlies::on()) {
            return;
        }
        \App\Support\FriendlyPairing::join($user);
        unset($this->waitingFriendlies, $this->friendlies, $this->competitionTiles, $this->freeFriendlySets);
        $this->dispatch('ui-toast', variant: 'success', text: __('You are in the friendly pool. Set your squad, the rival comes soon.'));
    }

    /** Wybrane rozgrywki w kroku „Rozgrywki” (albo pierwsze z rozgrywek gracza). */
    public function activeQuestionSet(): string
    {
        $sets = array_keys($this->questionSets);

        return in_array($this->questionSet, $sets, true) ? $this->questionSet : ($sets[0] ?? \App\Enums\CompetitionType::League->value);
    }

    /** Wszystkie pytania kolejki (zestawy wszystkich rozgrywek, Support\Questions). */
    #[Computed]
    public function allQuestions()
    {
        return $this->matchday ? \App\Support\Questions::for($this->matchday) : collect();
    }

    /** Pytania zestawu wybranych rozgrywek. */
    #[Computed]
    public function questions()
    {
        return $this->allQuestions->where('score_set', $this->activeQuestionSet())->values();
    }

    /** Wybór rozgrywek (kafelek albo odcinek biletu): pytania tego zestawu i wybór składu do tych rozgrywek. */
    public function pickSet(string $set): void
    {
        if (!isset($this->questionSets[$set])) {
            return;
        }

        $this->questionSet = $set;
        unset($this->questions, $this->previousAnswers);
        $this->followSet($set);
        $this->dispatch('designation-active', set: $set);
    }

    /** Rozgrywki wybrane w panelu składu (karta typu): te same rozgrywki w pytaniach. */
    #[On('designation-active')]
    public function syncSet(string $set): void
    {
        if (isset($this->questionSets[$set]) && $this->questionSet !== $set) {
            $this->questionSet = $set;
            unset($this->questions, $this->previousAnswers);
            $this->followSet($set);
        }
    }

    /** Odpowiedzi gracza: typ rozgrywek => (id pytania => QuestionAnswer). */
    #[Computed]
    public function myAnswers()
    {
        return $this->matchday ? \App\Support\Questions::answers(auth()->id(), $this->matchday) : collect();
    }

    /* ==================================================================
     | AKCJE
     * ================================================================*/

    /*
     * Zapis automatyczny (bez przycisku): Livewire woła metody updated<Własność>() po każdej zmianie pola
     * powiązanego przez wire:model albo $set.
     */

    /** Zmiana liczby goli Lecha: poprawiamy wartość i zapisujemy typ. */
    public function updatedLech(): void
    {
        $this->autosave();
    }

    /** Zmiana liczby goli rywala: poprawiamy wartość i zapisujemy typ. */
    public function updatedOpponent(): void
    {
        $this->autosave();
    }

    /** Odpowiedź na pytanie zestawu: 'yes', 'no' albo '' (pominięcie, także ponowny klik w wybraną odpowiedź). */
    public function answerQuestion(int $questionId, string $value): void
    {
        $question = $this->questions->firstWhere('id', $questionId);

        if (!$question || !$this->canPlay || $this->isFriendlySet((string) $question->score_set)) {
            return;
        }

        try {
            \App\Support\Questions::answer(auth()->user(), $question, match ($value) {
                'yes' => true,
                'no' => false,
                default => null,
            });
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());
        }

        unset($this->myAnswers, $this->setStatus);
        // Asystent typowania (przycisk „Pytania”) liczy odpowiedzi od nowa.
        $this->dispatch('answers-changed');
    }

    /** Poprzednie odpowiedzi gracza na te same pytania z banku (zestaw wybranych rozgrywek, Support\PlayerAssist). */
    #[Computed]
    public function previousAnswers(): array
    {
        return $this->matchday && auth()->id() ? \App\Support\PlayerAssist::previousAnswers((int) auth()->id(), $this->matchday, $this->questions) : [];
    }

    /** „Jak poprzednio” (18.12.2026): pytania bez odpowiedzi dostają odpowiedź i stronę z ostatniego razu. */
    public function answerLikeBefore(): void
    {
        $set = $this->activeQuestionSet();
        if (!$this->canPlay || $this->isFriendlySet($set)) {
            return;
        }

        $mine = $this->myAnswers->get($set, collect());
        $done = 0;
        try {
            foreach ($this->questions as $question) {
                $previous = $this->previousAnswers[$question->id] ?? null;
                if ($previous === null || $mine->has($question->id) || $question->voided) {
                    continue;
                }
                \App\Support\Questions::answer(auth()->user(), $question, $previous['answer']);
                \App\Support\Questions::side(auth()->user(), $question, $previous['side']);
                $done++;
            }
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());
        }

        unset($this->myAnswers, $this->setStatus);
        $this->dispatch('answers-changed');
        if ($done > 0) {
            $this->dispatch('ui-toast', variant: 'success', text: trans_choice('Answered :count question like before.|Answered :count questions like before.', $done, ['count' => $done]));
        }
    }

    /** „Zaproponuj podział” (18.12.2026): strony pytań z odpowiedzią według skuteczności gracza w kategoriach. */
    public function suggestSplit(): void
    {
        $set = $this->activeQuestionSet();
        if (!$this->canPlay || $this->isFriendlySet($set)) {
            return;
        }

        $mine = $this->myAnswers->get($set, collect());
        $answered = $this->questions->filter(fn ($q) => $mine->has($q->id))->values();
        if ($answered->isEmpty()) {
            $this->dispatch('ui-toast', variant: 'warning', text: __('Answer some questions first.'));

            return;
        }

        try {
            foreach (\App\Support\PlayerAssist::randomSides($answered) as $questionId => $side) {
                \App\Support\Questions::side(auth()->user(), $answered->firstWhere('id', $questionId), $side);
            }
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());
        }

        unset($this->myAnswers, $this->setStatus);
        $this->dispatch('ui-toast', variant: 'success', text: __('Sides drawn at random. You can still change them.'));
    }

    /** Strona bonusu pytania: 'attack' albo 'defense'. */
    public function questionSide(int $questionId, string $side): void
    {
        $question = $this->questions->firstWhere('id', $questionId);

        if (!$question || !$this->canPlay || $this->isFriendlySet((string) $question->score_set)) {
            return;
        }

        try {
            \App\Support\Questions::side(auth()->user(), $question, $side);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());
        }

        unset($this->myAnswers, $this->setStatus);
    }

    /** Przyciski + / − pod liczbą goli Lecha ('lech') albo rywala ('opponent'). */
    public function bump(string $side, int $delta): void
    {
        if (!in_array($side, ['lech', 'opponent'], true) || !$this->isOpen) {
            return;
        }

        $this->{$side} = (string) max(0, min(TipRules::MAX_GOALS, (int) $this->{$side} + ($delta > 0 ? 1 : -1)));
        $this->autosave();
    }

    /** Szybki wynik jednym kliknięciem (np. 2:1). */
    public function pick(int $lech, int $opponent): void
    {
        if (!$this->isOpen) {
            return;
        }

        $this->lech = (string) max(0, min(TipRules::MAX_GOALS, $lech));
        $this->opponent = (string) max(0, min(TipRules::MAX_GOALS, $opponent));
        $this->autosave();
    }

    /**
     * Gole z formularza do zapisu: puste pole -> 0,
     * liczba ujemna -> wartość bezwzględna (abs), wszystko, co dalej nie spełnia TipRules::goals()
     * (tekst, ułamek, więcej niż TipRules::MAX_GOALS), -> 0.
     */
    private static function normalizeGoals(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '0';
        }

        if (preg_match('/^-\d+$/', $value)) {
            $value = (string) abs((int) $value);
        }

        return (string) (\App\Support\TipRules::goals($value) ?? 0);
    }

    /** Zapisuje typ przez SaveTip (te same zasady co wcześniej przycisk „Zapisz typ”). */
    private function autosave(): void
    {
        $matchday = $this->matchday;

        if (!$matchday || !$this->isOpen) {
            return;
        }

        $this->lech = self::normalizeGoals($this->lech);
        $this->opponent = self::normalizeGoals($this->opponent);

        try {
            app(SaveTip::class)->handle(auth()->user(), $matchday, $this->lech, $this->opponent);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());

            return;
        }

        // Odświeżamy wyliczone dane (typ, statystyki premium), ale nie pola formularza.
        unset($this->tip, $this->fanTips);
        $this->savedTime = now()->format('H:i:s');
    }
}; ?>
<div class="flex w-full flex-col gap-6">
    {{-- Baner jak na stronie głównej --}}
    <x-page-banner :eyebrow="$this->season?->title ?? \App\Support\ClubText::game()" :title="\App\Support\ClubText::game()"
        :subtitle="__('Tip the score of the Lech match. You can change your tip until kickoff.')" />

    @if (!$this->season)
        <x-ui.card>
            <x-ui.text>{{ __('There is no active season right now.') }}</x-ui.text>
            @if ($this->statsSeason)
                <x-ui.text class="text-xs">{{ __('Tipping starts with the next season. Below: your numbers from :season.', ['season' => $this->statsSeason->title]) }}</x-ui.text>
            @endif
        </x-ui.card>
    @elseif (!$this->canPlay)
        <x-ui.card class="space-y-1">
            <x-ui.heading>{{ __('You are not taking part in this season') }}</x-ui.heading>
            <x-ui.text>
                {{ __('Your account needs a role (without a ban) and a place on the team list. Contact the administrator.') }}
            </x-ui.text>
        </x-ui.card>
    @elseif ($this->matchdays->isEmpty() || !$this->matchday)
        <x-ui.card>
            <x-ui.text>{{ __('No matchdays yet.') }}</x-ui.text>
        </x-ui.card>
    @endif

    @php
        // Bez aktywnego sezonu (albo bez miejsca w nim) typowania nie ma, ale zakładki ze statystykami, kadrą i rekordami zostają
        // (statystyki i rozgrywki z ostatniego zakończonego sezonu, statsSeason).
        $tipping = $this->season && $this->canPlay && $this->matchday;
        $tabs = [
            'tip' => ['pencil-square', __('Tipping')],
            'competitions' => ['trophy', __('Competitions')],
            'stats' => ['chart-bar', __('Statistics')],
            'club' => ['user-group', __('My squad')],
            'history' => ['clock', __('History and records')],
            'scalps' => ['fire', __('My scalps')],
            'blacklist' => ['no-symbol', __('Blacklist')],
        ];
        if (!$tipping) {
            unset($tabs['tip']);
        }
        if (!$this->statsSeason) {
            unset($tabs['competitions'], $tabs['stats']);
        }
        if (!isset($tabs[$tab])) {
            $tab = array_key_first($tabs);
        }
        $played = $this->matchday?->status === \App\Enums\MatchdayStatus::Played;
    @endphp

    {{-- Zakładki: segmentowy przełącznik --}}
    {{-- Ostrzeżenie „kartki” po kolejkach bez typu (App\Support\Inactivity); przycisk niepotrzebny, bo to już typowanie. --}}
    <x-inactivity-warning :tip-link="false" />

    <nav class="flex gap-1 overflow-x-auto rounded-2xl bg-ui-raised p-1 [scrollbar-width:none]" data-no-swipe>
        @foreach ($tabs as $key => [$icon, $label])
            <button type="button" wire:click="$set('tab', '{{ $key }}')"
                class="{{ $tab === $key ? 'bg-ui-surface text-ui-ink shadow' : 'text-ui-muted hover:text-ui-ink' }} flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-xl px-3 py-2 text-sm font-bold transition">
                <x-ui.icon :name="$icon" variant="micro" />
                {{ $label }}
                @if (in_array($key, ['scalps', 'blacklist'], true))
                    <x-ui.icon name="sparkles" variant="micro" class="text-ui-muted" />
                @endif
            </button>
        @endforeach
    </nav>

    @if ($tab === 'tip')
    {{--
        Wygląd 2.0: typowanie jako kreator krok po kroku (Wynik → Rozgrywki: skład i pytania → Bilet), wszystko kliknięciem.
        Pasek kolejek przewija się w bok; kropka = typowanie otwarte.
    --}}
    @php
        $md = $this->matchday;
        $statusChip = $this->isOpen ? ['good', __('Open')] : ($played ? ['club', __('Settled')] : ['default', __('Closed')]);
        $steps = ['score' => __('Score'), 'players' => __('Squad and questions')];
        if (!isset($steps[$step])) {
            $step = 'score';
        }
    @endphp

    {{--
        Kolejki sezonu. Telefon: pasek przesuwany palcem (bez widocznego suwaka), wybrana kolejka na środku.
        Komputer: wszystkie kolejki w jednym rzędzie bez przewijania; wybrana jest szersza (pełna nazwa rywala),
        pozostałe zwarte: numer, wynik albo data, skrót rywala (pełna nazwa w podpowiedzi).
    --}}
    <div class="-mx-3.5 flex snap-x gap-2 overflow-x-auto px-3.5 pb-1 [scrollbar-width:none] sm:mx-0 sm:grid sm:grid-cols-10 sm:gap-1.5 sm:overflow-visible sm:px-0 sm:pb-0" data-no-swipe
        x-init="if (window.innerWidth < 640) $el.querySelector('[aria-current]')?.scrollIntoView({ inline: 'center', block: 'nearest' })">
        @foreach ($this->matchdays as $option)
            @php
                $hasResult = $option->status === \App\Enums\MatchdayStatus::Played && $option->lech_goals !== null;
                $selected = $option->number === $this->number;
                $opponent = filled($option->opponent) ? $option->opponent : '…';
            @endphp
            <button type="button" wire:click="openMatchday({{ $option->number }})" wire:key="md-{{ $option->id }}" @if ($selected) aria-current="true" @endif
                title="{{ __('Matchday :number', ['number' => $option->number]) }}: {{ $opponent }}"
                @class([
                    'group relative flex w-28 shrink-0 snap-center flex-col items-start gap-0.5 overflow-hidden rounded-xl border px-3 pb-2 pt-2.5 text-start transition hover:-translate-y-0.5 sm:w-auto sm:min-w-0 sm:px-2.5',
                    'border-club bg-club text-club-ink shadow-md sm:col-span-2' => $selected,
                    'border-ui-line bg-ui-surface hover:border-club/40 hover:shadow-sm' => ! $selected,
                ])>
                {{-- Barwy rywala (16.12.2026): pasek u góry i skośne pasy w rogu (bez herbów, prawa do logotypów) --}}
                @if (filled($option->opponent))
                    @if ($rivalStripe = \App\Models\Rival::stripe(\App\Models\Rival::colorsFor($option->opponent)))
                        <span class="absolute inset-x-0 top-0 h-1" style="{{ $rivalStripe }}; box-shadow: 0 1px 0 color-mix(in srgb, var(--ui-ink) 28%, transparent)"></span>
                    @endif
                    <x-rival-bands :name="$option->opponent" :on-club="$selected" :class="$selected ? 'opacity-60' : 'opacity-50'" />
                @endif
                <span class="relative flex w-full items-center justify-between gap-1 text-xs font-medium opacity-80">
                    <span @class(['truncate', 'sm:hidden' => ! $selected])>{{ __('Matchday :number', ['number' => $option->number]) }}</span>
                    @unless ($selected)
                        <span class="hidden tabular-nums sm:inline">{{ $option->number }}.</span>
                    @endunless
                    @if (!$hasResult && $option->isOpenForTips())
                        <span class="size-2 shrink-0 rounded-full bg-good" title="{{ __('Tipping open') }}"></span>
                    @endif
                </span>
                <span @class(['relative w-full truncate font-medium', 'text-sm' => $selected, 'text-sm sm:text-xs' => ! $selected])>{{ $opponent }}</span>
                <span class="relative text-base font-semibold leading-tight tabular-nums">{{ $hasResult ? $option->scoreLine() : ($option->kickoff_at?->translatedFormat('j M') ?? '?:?') }}</span>
            </button>
        @endforeach
    </div>

    {{-- Twoje mecze w wybranych rozgrywkach: zaznaczona kolejka, na telefonie przesuwanie w bok --}}
    @include('partials.tip-path')

    <div class="lg:hidden"><x-ui.segmented wire:model.live="step" :options="$steps" /></div>

    {{--
        Telefon: jeden krok naraz. Komputer: wszystko na jednym ekranie: wynik i obok wybór rozgrywek,
        pod nimi skład i pytania wybranych rozgrywek, karty składów, a na końcu to, jak typują inni. Wszystko zapisuje się samo.
    --}}
    <div class="grid gap-6 lg:grid-cols-2 lg:items-stretch">
        <div @class(['flex min-w-0 flex-col gap-6', 'hidden lg:flex' => $step !== 'score'])>
        {{--
            Okno wyniku jak karta kolejki na stronie głównej (18.11.2026): niebieskie tło Lecha, drużyny z paskami barw klubów
            (gospodarz po lewej), liczniki z przyciskami po bokach, szybkie wyniki i zapisany typ w środku karty.
        --}}
        @php
            $tipSides = [
                ['name' => config('club.name', config('club.short_name')), 'lech' => true, 'model' => 'lech'],
                ['name' => $md->opponent, 'lech' => false, 'model' => 'opponent'],
            ];
            if (! $md->is_home) {
                $tipSides = array_reverse($tipSides);
            }
        @endphp
        @if ($md->isReady() && $this->isOpen && $this->canPlay)
            <x-coach-tip id="score" step="1" :title="__('Tip the score after 90 minutes')">{{ __('Exact score: 3 points, the right goal difference: 2, only the outcome: 1. You can change it until kick-off and it saves itself.') }}</x-coach-tip>
        @endif
        <section @class(['relative flex flex-1 flex-col justify-between gap-5 overflow-hidden rounded-2xl bg-linear-to-br from-lech-900 via-lech-800 to-lech-600 px-5 py-5 text-white shadow-md sm:px-7', 'tip-revealed' => $revealed])
            x-data x-on:tip-revealed.window="window.ui.confetti(70); window.ui.vibrate()">
            @if ($revealed)
                {{-- Błysk przez tablicę przy odkryciu (element wstawiany raz, więc animacja gra tylko raz) --}}
                <div class="tip-sweep" aria-hidden="true"></div>
            @endif
            <div class="pointer-events-none absolute inset-0 bg-[radial-gradient(90%_70%_at_100%_0%,rgb(255_255_255/0.12),transparent_60%)]"></div>
            {{-- Nowy styl (02.12.2026): ukośne pasy i złota plakietka kolejki jak na karcie meczu na stronie głównej --}}
            <div class="ui-stripes pointer-events-none absolute inset-0"></div>
            <div class="relative flex items-start justify-between gap-2 text-xs font-bold uppercase tracking-wider text-lech-100">
                <span>
                    <span class="me-1 rounded-md bg-(--club-accent) px-2 py-0.5 font-extrabold text-(--club-deep)">{{ __('Matchday :number', ['number' => $md->number]) }}</span> {{ $md->kickoff_at ? $md->kickoff_at->translatedFormat('D j M, H:i') : __('not set yet') }}
                    @if ($md->competitionLabel())
                        · {{ $md->competitionLabel() }}
                    @endif
                </span>
                <x-ui.chip :variant="$statusChip[0]">{{ $statusChip[1] }}</x-ui.chip>
            </div>

            @if (!$md->isReady())
                <p class="relative py-8 text-center opacity-85">{{ $md->is_draft && $md->isFilled() ? __('The matchday is being prepared. Tipping opens once the admin publishes it.') : __('The opponent and date are not set yet, so tipping is not open.') }}</p>
            @else
                @php $needsTip = $this->isOpen && !$this->tip; @endphp
                {{-- Obie strony równej wysokości (items-stretch): paski barw i nazwy od góry, liczniki zawsze w jednej linii
                     na dole, nawet gdy nazwa jednej drużyny łamie się na dwie linie („Lech Poznań”) --}}
                <div class="relative my-auto grid grid-cols-[1fr_auto_1fr] items-stretch gap-3 sm:gap-6">
                    @foreach ($tipSides as $index => $side)
                        @if ($index === 1)
                            <div class="grid size-11 self-center place-items-center rounded-full bg-white/15 text-xs font-black uppercase tracking-widest ring-1 ring-white/25 sm:size-14 sm:text-sm">vs</div>
                        @endif
                        <div class="flex min-w-0 flex-col items-center gap-1.5 text-center">
                            @if ($stripe = \App\Models\Rival::stripe($side['lech'] ? \App\Models\Rival::LECH_COLORS : \App\Models\Rival::colorsFor($side['name'])))
                                <span class="h-2 w-20 rounded-full shadow-sm ring-1 ring-black/10 sm:w-28" style="{{ $stripe }}"></span>
                            @endif
                            <span class="{{ $side['lech'] ? 'drop-shadow-[0_0_14px_rgb(96_165_250/0.8)]' : '' }} max-w-full font-display text-lg font-bold leading-tight sm:text-2xl xl:text-3xl">{{ $side['name'] }}</span>
                            @unless ($needsTip)
                                <x-ui.counter inline class="tip-counter mt-auto pt-1" wire:model.live="{{ $side['model'] }}" :max="\App\Support\TipRules::MAX_GOALS" :disabled="!$this->isOpen" />
                            @endunless
                        </div>
                    @endforeach
                </div>

                {{-- Bez typu: zamiast liczników kafelek, dopiero kliknięcie zapisuje 0:0 (wejście na stronę niczego nie ustawia) --}}
                @if ($needsTip && $this->canPlay)
                    <button type="button" wire:click="startTip" x-on:click="$el.classList.add('tip-tile-out')"
                        class="tip-tile relative mx-auto flex w-full max-w-sm flex-col items-center gap-1 rounded-2xl px-6 py-5 text-center transition active:scale-[0.98]">
                        <x-ui.icon name="pencil-square" class="size-7 text-(--club-accent)" />
                        <span class="font-display text-xl font-bold">{{ __('Make your tip') }}</span>
                        <span class="text-xs text-lech-100">{{ __('Tap to start from 0:0, then set your score.') }}</span>
                    </button>
                @endif

                @if ($played)
                    <div class="relative flex flex-wrap justify-center gap-2">
                        <x-ui.chip variant="club">{{ __('Final score: :score.', ['score' => $md->scoreLine()]) }}</x-ui.chip>
                        @if ($first = $this->scores->first())
                            <x-ui.chip variant="gold">{{ __('Points for the tip: :points of 3.', ['points' => $first->tip_points]) }}</x-ui.chip>
                        @endif
                    </div>
                @endif

                <div class="relative space-y-3 border-t border-white/15 pt-4">
                    @if ($this->isOpen)
                        {{--
                            Szybkie wyniki jako pigułki, wybrany w złocie; na telefonie jeden rząd przewijany w bok, szerzej jeden rząd
                            dziewięciu równych pigułek (2.4.130: wcześniej ostatni wynik spadał sam do drugiego rzędu).
                            Zestaw to wyniki Lecha (najpierw zwycięstwa), a napis jest w kolejności gospodarz:gość,
                            więc na wyjeździe zwycięstwo 2:1 Lecha to pigułka „1:2”.
                        --}}
                        <div class="-mx-1 flex gap-1.5 overflow-x-auto px-1 pb-1 [scrollbar-width:none] sm:mx-0 sm:grid sm:grid-cols-9 sm:overflow-visible sm:px-0" role="group" aria-label="{{ __('Quick scores') }}">
                            @foreach ([[1, 0], [2, 0], [2, 1], [3, 1], [1, 1], [0, 0], [2, 2], [0, 1], [1, 2]] as [$quickLech, $quickOpp])
                                <button type="button" wire:click="pick({{ $quickLech }}, {{ $quickOpp }})" @class([
                                    'ui-num min-h-10 shrink-0 rounded-full border px-3.5 py-1.5 text-sm font-bold transition active:scale-95 sm:min-w-0 sm:px-0',
                                    'border-(--club-accent) bg-(--club-accent) text-(--club-deep)' => (int) $this->lech === $quickLech && (int) $this->opponent === $quickOpp,
                                    'border-white/20 bg-white/10 hover:bg-white/20' => ! ((int) $this->lech === $quickLech && (int) $this->opponent === $quickOpp),
                                ])>{{ $md->orderScore($quickLech, $quickOpp) }}</button>
                            @endforeach
                        </div>
                    @endif
                    <p class="flex items-center justify-center gap-1.5 text-center text-xs text-lech-100">
                        @if ($this->tip)
                            {{-- Po każdym zapisie ikona wskakuje na nowo (nowy klucz = nowy element, 18.12.2026) --}}
                            <span wire:key="tip-saved-{{ $this->tip->saved_at->getTimestamp() }}" class="ui-pop inline-flex"><x-ui.icon name="check-circle" variant="micro" class="text-green-400" /></span>
                            {{ __('Saved tip: :score, last change :time.', ['score' => $this->tip->score($md->is_home), 'time' => $this->tip->saved_at->translatedFormat('j F, H:i:s')]) }}
                        @else
                            {{ __('You have not tipped this matchday yet.') }}
                        @endif
                    </p>
                    {{-- „Mój typ” jako grafika do relacji: zaprasza znajomych do gry --}}
                    @if ($this->tip)
                        <div class="flex justify-center">
                            <button type="button" x-on:click="$dispatch('ui-sheet', { name: 'my-tip-story' })"
                                class="inline-flex items-center gap-1.5 rounded-full bg-white/15 px-4 py-1.5 text-sm font-bold ring-1 ring-white/25 transition hover:bg-white/25">
                                <x-ui.icon name="share" variant="micro" /> {{ __('Show off your tip') }}
                            </button>
                        </div>
                        {{-- Zaproszenia (15.12.2026): po zapisanym typie przypomnienie o premium za poleconych --}}
                        <div class="flex justify-center">
                            <a href="{{ route('support') }}#zapros" wire:navigate class="inline-flex items-center gap-1 text-xs font-semibold text-lech-100 underline-offset-2 hover:text-white hover:underline">
                                <x-ui.icon name="user-plus" variant="micro" class="size-3.5 text-(--club-accent)" /> {{ __('Invite a friend and get premium') }}
                            </a>
                        </div>
                    @endif
                </div>
            @endif
        </section>

        @if ($this->tip && $md->isReady())
            {{-- display: contents (2.4.130): pusty korzeń okna nie dokłada odstępu gap-6 pod kartą, więc karta kończy się równo z kafelkami obok --}}
            <x-ui.modal name="my-tip-story" class="w-full md:w-[26rem]" style="display: contents">
                <div class="space-y-4">
                    <x-ui.heading size="lg">{{ __('Show off your tip') }}</x-ui.heading>
                    <x-ui.text>{{ __('Tap the share icon on the graphic to post it in a story or send it to friends.') }}</x-ui.text>
                    <x-my-tip-story :matchday="$md" :tip="$this->tip" :sides="$tipSides" :team="auth()->user()->team_name ?: auth()->user()->name" wire:key="story-{{ $this->tip->score($md->is_home) }}" />
                </div>
            </x-ui.modal>
        @endif

        @if ($md->isReady())
            <x-ui.button class="lg:hidden" wire:click="$set('step', 'players')">{{ __('Next: :step', ['step' => $steps['players']]) }}</x-ui.button>
        @endif
        </div>

        {{-- Telefon (2.4.125): zamiast kafelków zwarte zakładki rozgrywek nad kartą składu i pytań --}}
        <div class="hidden min-w-0 flex-col lg:flex">
            @include('partials.tip-competitions')
        </div>
    </div>

    {{-- Skład i pytania wybranych rozgrywek --}}
    @if ($md->isReady() && count($this->questionSets) > 0)
    <div @class(['flex flex-col gap-4', 'hidden lg:flex' => $step !== 'players'])>
        @if ($this->isOpen && $this->canPlay)
            <div class="grid gap-3 lg:grid-cols-2">
                <x-coach-tip id="squad" step="2" :title="__('Pick your players in every competition')">{{ __('Click a competition tile and pick up to :count Lech players. A goal or assist gives +1 attack, a clean sheet of a goalkeeper or defender +1 defence. Then the next tile.', ['count' => \App\Support\Designation::value('max_players')]) }}</x-coach-tip>
                <x-coach-tip id="questions" step="3" :title="__('Answer the questions')">{{ __('Choose Yes or No and pick the swords (attack) or the shield (defence). A correct answer adds that side to your duel.') }}</x-coach-tip>
            </div>
        @endif
        {{--
            Układ 2.4.125 (23.12.2026): asystent, zakładki rozgrywek (na telefonie przyklejone u góry), karta w barwach
            wybranych rozgrywek ze składem obok pytań (wiersze składu i pytań tej samej wysokości), pod nią wolni zawodnicy.
        --}}
        <livewire:pages::home.designation-panels part="assist" :chooser="false" :active="$this->activeQuestionSet()" :matchday-id="$md->id" :key="'designation-assist-' . $md->id" />
        @include('partials.tip-tabs')
        @php
            $cardSet = $this->activeQuestionSet();
            $cardTile = collect($this->competitionTiles)->first(fn ($e) => empty($e['free']) && $e['type']->scoreSet()->value === $cardSet);
        @endphp
        <section id="tip-card" class="comp-banner scroll-mt-32 rounded-2xl p-3 sm:p-4" style="{{ $this->questionSets[$cardSet]['style'] ?? '' }}">
            <div class="relative z-10 mb-3 min-w-0">
                <div class="truncate text-xs font-extrabold uppercase tracking-widest text-(--c-accent)">{{ $this->questionSets[$cardSet]['label'] ?? '' }}</div>
                @if ($cardTile && filled($cardTile['status'] ?? null))
                    <div class="truncate text-xs opacity-85">{{ $cardTile['status'] }}</div>
                @endif
            </div>
            {{-- 2.4.127: trzy wspólne rzędy (nagłówek, wiersze, legenda), które skład i pytania dzielą przez grid-rows-subgrid --}}
            <div class="relative z-10 grid gap-4 lg:grid-cols-[minmax(0,.72fr)_minmax(0,1.28fr)] lg:grid-rows-[auto_1fr_auto] lg:gap-x-6 lg:gap-y-2">
                <div class="min-w-0 lg:row-span-3 lg:grid lg:grid-rows-subgrid">
                    <livewire:pages::home.designation-panels part="squad" :chooser="false" :active="$this->activeQuestionSet()" :matchday-id="$md->id" :key="'designation-squad-' . $md->id" />
                </div>
                <div class="min-w-0 border-t border-white/15 pt-3 lg:row-span-3 lg:grid lg:grid-rows-subgrid lg:border-s lg:border-t-0 lg:ps-6 lg:pt-0">
                    @include('partials.tip-questions')
                </div>
            </div>
        </section>
        <livewire:pages::home.designation-panels part="select" :chooser="false" :active="$this->activeQuestionSet()" :matchday-id="$md->id" :key="'designation-select-' . $md->id" />
        <livewire:pages::home.designation-panels part="cards" :active="$this->activeQuestionSet()" :matchday-id="$md->id" :key="'designation-cards-' . $md->id" />
    </div>
    @endif

    @if ($md->isReady())
    <div @class(['flex flex-col gap-6', 'hidden lg:flex' => $step !== 'score'])>
        {{--
            Jak typują kibice (25.12.2026): rozkład typów dla każdego (RivalPages::crowdFor), po zapisaniu typu także „Twój typ”
            i najczęstszy wynik. Premium dokłada mapę wyników (od 0:0 do 3+:3+) i najczęściej wybieranych zawodników.
        --}}
        @if ($this->fanTips)
            @php
                $fanTips = $this->fanTips;
            @endphp
            <div class="space-y-4 rounded-2xl border border-ui-line bg-ui-surface p-4 shadow-sm sm:p-5">
                @include('partials.rival-crowd', ['crowd' => $fanTips, 'name' => (string) $this->matchday->opponent, 'colors' => \App\Models\Rival::colorsFor((string) $this->matchday->opponent), 'clubShort' => (string) config('club.short_name', 'Lech'), 'home' => (bool) $this->matchday->is_home, 'title' => __('How the others tip')])

                @if ($this->premium && $fanTips['count'] > 0)
                    @php
                        $grid = \App\Support\RivalPages::grid($fanTips['scores'], $fanTips['count']);
                        $gridMax = max(1, max(array_map('max', $grid)));
                        $myCell = $this->tip ? [min(3, (int) $this->tip->lech_goals), min(3, (int) $this->tip->opponent_goals)] : null;
                        $crowdPlayers = \App\Support\MatchdayInsights::players($this->matchday);
                        $crowdColors = ['league' => 'league_1', 'cup' => 'cup', 'champions' => 'champions', 'legends' => 'legends'];
                    @endphp
                    {{-- Mapa wyników: wiersze to gole Lecha, kolumny gole rywala, im ciemniej, tym więcej typów; własny typ w złotej ramce --}}
                    <div>
                        <p class="mb-1.5 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-ui-muted">
                            {{ __('Score map') }} <x-premium-badge />
                        </p>
                        <div class="grid grid-cols-[auto_repeat(4,minmax(0,1fr))] gap-1 text-center text-xs tabular-nums">
                            <span class="self-end pe-1 text-[10px] leading-tight text-ui-muted">{{ config('club.short_name') }}↓</span>
                            @foreach (['0', '1', '2', '3+'] as $col)
                                <span class="text-ui-muted">{{ $col }}</span>
                            @endforeach
                            @foreach ($grid as $row => $cells)
                                <span class="pe-1 text-ui-muted">{{ $row === 3 ? '3+' : $row }}</span>
                                @foreach ($cells as $col => $percent)
                                    @php
                                        $share = $percent / $gridMax;
                                        $isMine = $myCell === [$row, $col];
                                    @endphp
                                    <span @class(['ui-rise rounded-md py-1.5', 'font-bold ring-2 ring-gold' => $isMine, 'text-white' => $share > 0.5])
                                        style="--i: {{ $row * 4 + $col }}; background: color-mix(in srgb, var(--ui-club) {{ (int) round($share * 85) + 5 }}%, transparent)"
                                        title="{{ config('club.short_name') }} {{ $row === 3 ? '3+' : $row }}:{{ $col === 3 ? '3+' : $col }} {{ $this->matchday->opponent }}">{{ $percent }}%</span>
                                @endforeach
                            @endforeach
                        </div>
                        <p class="mt-1 text-[11px] text-ui-muted">{{ __('Rows: goals of :club, columns: goals of :rival.', ['club' => config('club.short_name'), 'rival' => $this->matchday->opponent]) }}</p>
                    </div>

                    {{-- Najczęściej wybierani zawodnicy: cztery bloki typów rozgrywek, po trzech zawodników --}}
                    <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ($crowdPlayers as $crowdSet => $crowdBlock)
                        <div class="comp-banner rounded-lg p-2" style="{{ \App\Support\CompetitionColors::style($crowdColors[$crowdSet]) }}">
                            <div class="relative z-10 flex items-center justify-between gap-2 text-[11px] font-semibold uppercase tracking-wide">
                                <span class="truncate">{{ $crowdBlock['label'] }}</span>
                                <span class="shrink-0 font-semibold opacity-80" title="{{ __('Clubs with a line-up') }}">{{ $crowdBlock['clubs'] }}</span>
                            </div>
                            <ol class="relative z-10 mt-1.5 space-y-1">
                                @forelse ($crowdBlock['top'] as $crowdPlayer)
                                    <li class="flex items-center gap-1.5 rounded bg-white/90 px-1.5 py-0.5 text-[11px] text-zinc-900">
                                        <span class="w-3 shrink-0 text-[9px] font-semibold opacity-60">{{ $crowdPlayer['position'] }}</span>
                                        <span class="min-w-0 flex-1 truncate font-semibold">{{ $crowdPlayer['name'] }}</span>
                                        <span class="shrink-0 tabular-nums opacity-70">{{ $crowdPlayer['percent'] }}%</span>
                                    </li>
                                @empty
                                    <li class="text-[11px] opacity-80">{{ __('Nobody fielded yet.') }}</li>
                                @endforelse
                            </ol>
                        </div>
                    @endforeach
                </div>
                @elseif (!$this->premium)
                    <x-premium-lock :title="__('Score map and players')"
                        :text="__('With premium you see the map of all scores and which Lech players the others pick.')" />
                @endif
            </div>
        @elseif (! $this->premium)
            <x-premium-lock :title="__('How the others tip')"
                :text="__('With premium you see live how the other players tip this match.')" />
        @endif
    </div>
    @endif

    @else
        @include('partials.tips-tabs')
    @endif
</div>
