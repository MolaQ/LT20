<?php

use App\Enums\CompetitionType;
use App\Models\Competition;
use App\Models\FinalStanding;
use App\Models\HallOfFameAward;
use App\Models\Season;
use App\Models\TeamLike;
use App\Models\User;
use App\Support\HallOfFame;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Strona zespołu (etap 14): punkty Hall of Fame i miejsce w rankingu wszech czasów, gablota z trofeami
 * oraz historia zakończonych sezonów (miejsca w rozgrywkach i zdobyte punkty).
 * W banerze licznik wyświetleń (oko, raz na sesję odwiedzającego, bez właściciela) i polubienia (niebieskie serduszko).
 * Zakładka „Kadra” (17.11.2026, domyślna; przegląd pod ?widok=przeglad): dorobek zawodników wystawionych przez drużynę (Support\TeamSquad),
 * swoją widzi każdy, cudzą tylko premium. Zakładka „Nagrody” (?widok=nagrody, 20.11.2026): miejsce drużyny w wyścigu o nagrody
 * indywidualne sezonu i sąsiedzi w tabeli (Support\AwardRace), pełne tabele na /nagrody.
 * Zakładka „Ustawienia” (?widok=ustawienia, 15.12.2026, tylko właściciel): nazwa drużyny i herb w „Moim klubie”,
 * bo gracze nie szukali ich w ustawieniach konta (te same komponenty co w Ustawieniach → Profil → Drużyna).
 */
new #[Layout('layouts::public')] class extends Component {
    public User $user;

    /** Zakładki profilu; od 16.12.2026 w ścieżce adresu (/teams/1-nazwa/nagrody), kadra bez dopisku. */
    public const TABS = ['kadra', 'przeglad', 'wyniki', 'statystyki', 'nagrody', 'odznaki', 'ustawienia'];

    /** Zakładka: kadra (domyślna, 17.11.2026), przegląd, wyniki, statystyki, nagrody, odznaki albo ustawienia (właściciel). */
    public string $tab = 'kadra';

    /** Odświeżenie banera po zapisaniu herbu albo nazwy w zakładce „Ustawienia” (15.12.2026). */
    #[\Livewire\Attributes\On('crest-saved')]
    #[\Livewire\Attributes\On('team-saved')]
    public function refreshTeam(): void
    {
        $this->user->refresh();
    }

    public function mount(User $user, ?string $widok = null): void
    {
        $this->user = $user;

        // Stary adres z parametrem (?widok=nagrody) przekierowujemy na ścieżkę, nieznaną zakładkę na kadrę.
        $legacy = request()->query('widok');
        if ($widok === null && is_string($legacy) && $legacy !== '') {
            $this->redirect($this->tabUrl(in_array($legacy, self::TABS, true) ? $legacy : 'kadra'));

            return;
        }
        $this->tab = in_array($widok, self::TABS, true) ? $widok : 'kadra';
        $this->showStandIn = ! $user->hide_stand_in;

        $this->countView();
        $this->describeForSearch();
    }

    /** Trofeum zastępcze w pustej gablocie widoczne (ustawienie właściciela, 16.12.2026). */
    public bool $showStandIn = true;

    public function updatedShowStandIn(): void
    {
        abort_unless(auth()->id() === $this->user->id, 403);
        $this->user->forceFill(['hide_stand_in' => ! $this->showStandIn])->save();
        $this->dispatch('ui-toast', variant: 'success', text: __('Saved.'));
    }

    /** Adres profilu z zakładką w ścieżce; kadra (domyślna) bez dopisku. */
    public function tabUrl(string $tab): string
    {
        return route('team.show', $tab === 'kadra' ? ['user' => $this->user] : ['user' => $this->user, 'widok' => $tab]);
    }

    /** Po kliknięciu zakładki podmieniamy adres w pasku przeglądarki bez przeładowania strony. */
    public function updatedTab(): void
    {
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'kadra';
        }
        $this->js('history.replaceState(history.state, "", '.json_encode($this->tabUrl($this->tab)).')');
    }

    /** Wyświetlenie klubu: raz na sesję odwiedzającego; wejścia właściciela się nie liczą. */
    private function countView(): void
    {
        $key = 'team-viewed.'.$this->user->id;
        if (auth()->id() === $this->user->id || session()->has($key)) {
            return;
        }

        session()->put($key, true);
        // Bez zmiany updated_at użytkownika.
        DB::table('users')->where('id', $this->user->id)->increment('profile_views');
        $this->user->profile_views++;
    }

    #[Computed]
    public function likes(): int
    {
        return TeamLike::where('user_id', $this->user->id)->count();
    }

    #[Computed]
    public function likedByMe(): bool
    {
        return auth()->check() && TeamLike::where('user_id', $this->user->id)->where('liker_id', auth()->id())->exists();
    }

    /** Serduszko: polubienie albo jego cofnięcie (zalogowani, nie swój klub). */
    public function toggleLike(): void
    {
        abort_unless(auth()->check() && auth()->id() !== $this->user->id, 403);

        $deleted = TeamLike::where('user_id', $this->user->id)->where('liker_id', auth()->id())->delete();
        if (! $deleted) {
            TeamLike::create(['user_id' => $this->user->id, 'liker_id' => auth()->id()]);
        }

        unset($this->likes, $this->likedByMe);
    }

    public function render(): View
    {
        // Nazwa klubu z dopiskiem o typerze Lecha (SEO 24.12.2026): kibic szukający klubu z gry trafia prosto na profil.
        $name = $this->user->team_name ?: $this->user->name;

        return $this->view()->title(filled($this->user->team_name) ? __(':team – club in the Lech Poznań predictor', ['team' => $name]) : $name);
    }

    /**
     * Opis i obrazek podglądu linku do klubu (SEO 24.12.2026): nazwa klubu, liga w obecnym sezonie, trofea.
     * Poza wyszukiwarkami: konto bez nazwy klubu (tytuł byłby imieniem i nazwiskiem gracza) i zakładka „Ustawienia”.
     */
    private function describeForSearch(): void
    {
        $user = $this->user;
        if (blank($user->team_name) || $this->tab === 'ustawienia') {
            \App\Support\Seo::noindex();
        }
        $league = $this->currentLeague;
        $text = __(':team in #LechTYPER: trophies, Hall of Fame points and season history.', ['team' => $user->team_name ?: $user->name]);
        if ($league !== null && $this->currentSeason) {
            $text = __(':team – club in #LechTYPER, the Lech Poznań predictor. League: :league (:season). Trophies, Hall of Fame points and season history.',
                ['team' => $user->team_name ?: $user->name, 'league' => $league['label'], 'season' => $this->currentSeason->title]);
        }
        \App\Support\Seo::description($text);
        \App\Support\Seo::ogImage(route('og.team', $user));

        // Link „Mój sezon” (25.12.2026, partials/season-wrap): przegląd klubu z ?sezon=ID ma w podglądzie kartę podsumowania sezonu.
        $seasonId = request()->query('sezon');
        if ($this->tab === 'przeglad' && is_numeric($seasonId) && \App\Support\Modules::enabled(\App\Support\Modules::SEASON_CARDS) && ($season = Season::find((int) $seasonId))) {
            \App\Support\Seo::ogImage(route('og.season', ['user' => $user, 'season' => $season, 'format' => 'x']));
        }
    }

    /** Sezon do sekcji „Rozgrywki w sezonie”: aktywny albo zatwierdzony (przed startem), a bez nich ostatnio zakończony. */
    #[Computed]
    public function currentSeason(): ?Season
    {
        return Season::whereIn('status', [\App\Enums\SeasonStatus::Active->value, \App\Enums\SeasonStatus::Approved->value])->orderByDesc('number')->first()
            ?? Season::where('status', \App\Enums\SeasonStatus::Finished->value)->orderByDesc('number')->first();
    }

    /**
     * Liga, w której zespół gra w sezonie (z miejsca na liście, także gdy dołączył w trakcie sezonu i nie ma jeszcze meczów),
     * z linkiem do tabeli z wyróżnionym zespołem. Null: brak miejsca na liście sezonu.
     *
     * @return array{label: string, url: ?string}|null
     */
    #[Computed]
    public function currentLeague(): ?array
    {
        $season = $this->currentSeason;
        $team = $season ? \App\Models\SeasonTeam::where('season_id', $season->id)->where('user_id', $this->user->id)->first() : null;

        if (!$season || !$team) {
            return null;
        }

        $league = \App\Enums\League::forPosition((int) $team->position);
        $row = collect($this->seasonCompetitions)->first(fn ($r) => ! $r['missing'] && in_array($r['type'], [CompetitionType::League, CompetitionType::Swiss], true));

        return ['label' => $row['name'] ?? $league->label(), 'url' => $row['url'] ?? null];
    }

    /**
     * Rozgrywki zespołu w sezonie: miejsce w tabeli albo etap (puchar, Liga Legend) i link do wyników
     * z wyróżnionym zespołem (?team=), na kolejce jego ostatniego meczu.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function seasonCompetitions(): array
    {
        $season = $this->currentSeason;
        if (!$season) {
            return [];
        }

        $rows = array_map(function (array $row) use ($season) {
            $lastMatch = end($row['matches']);
            $round = $row['eliminated_round'] ?? ($lastMatch ? $lastMatch['round'] : null);
            $params = ['season_slug' => 'sezon-' . $season->number, 'competition_slug' => $row['slug']];
            if ($round) {
                $params['round_slug'] = 'kolejka-' . $round;
            }
            $row['url'] = route('results', $params) . '?team=' . $row['team_id'];
            $row['out'] = (bool) $row['eliminated_round'];
            $row['missing'] = false;

            return $row;
        }, \App\Support\PlayerStats::competitions($this->user, $season));

        // Zawsze cztery miejsca (liga, puchar, puchary europejskie, Liga Legend): rozgrywki sezonu, w których zespół
        // nie gra, też mają kafel z informacją, że go tam nie ma. Miejsca, których w sezonie nie ma wcale, pomijamy.
        $slot = fn (CompetitionType $type) => match (true) {
            in_array($type, [CompetitionType::League, CompetitionType::Swiss], true) => 'league',
            $type->isEuropean() => 'european',
            default => $type->value,
        };
        $bySlot = collect($rows)->groupBy(fn ($row) => $slot($row['type']));
        $existing = Competition::where('season_id', $season->id)->get()->groupBy(fn ($c) => $slot($c->type));
        $tiles = [];

        foreach (['league', CompetitionType::Cup->value, 'european', CompetitionType::Legends->value] as $key) {
            if ($bySlot->has($key)) {
                array_push($tiles, ...$bySlot[$key]);
            } elseif ($existing->has($key)) {
                $competition = $existing[$key]->sortBy('tier')->first();
                $tiles[] = [
                    'name' => $key === 'european' ? __('European cups') : ($key === 'league' ? __('League') : $competition->type->label()),
                    'type' => $competition->type,
                    'trophy' => $key === 'european' ? CompetitionType::Champions->value : $competition->trophyKey(),
                    'status' => $key === 'european' ? __('Did not qualify') : __('Not taking part'),
                    'points' => null,
                    'url' => null,
                    'out' => true,
                    'missing' => true,
                ];
            }
        }

        return $tiles;
    }

    /** Statystyki sezonu: swoje widzi każdy, cudze tylko premium (null = zablokowane albo brak sezonu). */
    /**
     * Sezon w liczbach (PremiumStats::wrap) dla każdego odwiedzającego, jak karta w „Moje statystyki”.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function seasonWrap(): ?array
    {
        return $this->currentSeason ? \App\Support\PremiumStats::wrap($this->user, $this->currentSeason) : null;
    }

    /** Podsumowanie ostatniego zakończonego sezonu (2.4.122), przez pierwsze kolejki nowego sezonu. */
    #[Computed]
    public function summarySeason(): ?\App\Models\Season
    {
        return \App\Support\PremiumStats::summarySeason($this->currentSeason);
    }

    #[Computed]
    public function summaryWrap(): ?array
    {
        return $this->summarySeason ? \App\Support\PremiumStats::wrap($this->user, $this->summarySeason) : null;
    }

    #[Computed]
    public function seasonStats(): ?array
    {
        $viewer = auth()->user();
        $allowed = $viewer && ($viewer->id === $this->user->id || \App\Support\Premium::isActive($viewer));

        return $allowed && $this->currentSeason ? \App\Support\PlayerStats::season($this->user, $this->currentSeason) : null;
    }

    /**
     * Bilans sparingów (mecze towarzyskie, tylko prestiż).
     *
     * @return array{played: int, won: int, drawn: int, lost: int}
     */
    #[Computed]
    public function friendlyRecord(): array
    {
        return \App\Support\Friendlies::record($this->user->id);
    }

    #[Computed]
    public function awards()
    {
        return HallOfFameAward::with('season:id,number')->where('user_id', $this->user->id)->get();
    }

    #[Computed]
    public function total(): float
    {
        return round((float) $this->awards->sum('points'), 1);
    }

    /** Miejsce w rankingu wszech czasów (null, gdy zespół nie ma jeszcze punktów). */
    #[Computed]
    public function rank(): ?int
    {
        if ($this->awards->isEmpty()) {
            return null;
        }

        $better = HallOfFameAward::query()
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->havingRaw('sum(points) > ?', [$this->total])
            ->select('user_id')
            ->get()
            ->count();

        return $better + 1;
    }

    /**
     * Gablota: trofea pogrupowane według rodzaju, z sezonami zdobycia.
     *
     * @return array<int, array{key: string, label: string, count: int, seasons: array<int, string>}>
     */
    #[Computed]
    public function cabinet(): array
    {
        $names = HallOfFame::trophies();

        return $this->awards->whereNotNull('trophy')
            ->groupBy('trophy')
            ->map(fn($rows, $key) => [
                'key' => $key,
                'label' => $names[$key] ?? $key,
                'count' => $rows->count(),
                // Sezony rosnąco po numerze (sortowanie zapisu rzymskiego alfabetycznie dawało I, II, IV, IX, V).
                'seasons' => $rows->sortBy(fn ($a) => $a->season?->number)->map(fn ($a) => $a->season?->roman_number)->filter()->unique()->values()->all(),
                // Najskuteczniejszy typer roku (2.4.179): zamiast sezonów rok albo lata, np. „2026”.
                ...($key === \App\Support\YearSeasons::YEAR_TROPHY && ($years = \App\Support\YearSeasons::awardYears($rows)) !== []
                    ? ['note' => implode(', ', $years)] : []),
            ])
            // Niebieski proporzec (27.12.2026): trofeum przechodnie i pamiątka z liczbą na wyświetlaczu, liczone na żywo.
            ->values()
            ->concat(\App\Support\Pennant::cabinet((int) $this->user->id))
            // Kolejność trofeów z panelu Hall of Fame (HallOfFame::trophyRank), domyślnie według ważności.
            ->sortBy(fn($item) => HallOfFame::trophyRank($item['key']))
            ->values()
            ->all();
    }

    /**
     * Historia sezonów (App\Support\TeamHistory): rozgrywki, wynik, zmiana ligi, punkty Hall of Fame.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function history(): array
    {
        return \App\Support\TeamHistory::for($this->user->id, null, $this->awards);
    }

    /**
     * Zakładka „Statystyki” (?widok=statystyki, 16.12.2026): rekordy, najlepsze miejsca i rozgrywki sezon po sezonie widzi
     * każdy; postęp na tle wszystkich, percentyle, nawyki i rywali właściciel zawsze, a cudze tylko premium.
     *
     * @return array<string, mixed>
     */
    /**
     * Zakładka Wyniki (16.12.2026): mecze zespołu we wszystkich rozgrywkach bieżącego sezonu, jak Typuj → Rozgrywki.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function teamCompetitions(): array
    {
        return $this->currentSeason ? array_values(\App\Support\PlayerStats::competitions($this->user, $this->currentSeason)) : [];
    }

    #[Computed]
    public function teamStats(): array
    {
        $viewer = auth()->user();
        $full = $viewer && ($viewer->id === $this->user->id || \App\Support\Premium::isActive($viewer));
        $season = $this->currentSeason;

        $data = [
            'full' => (bool) $full,
            'records' => \App\Support\TeamRecords::matches($this->user),
            'history' => \App\Support\PlayerStats::history($this->user),
            'journey' => \App\Support\TeamRecords::journey($this->user),
            'best_season' => \App\Support\PlayerStats::bestSeason($this->user),
            'season' => $season ? \App\Support\PlayerStats::season($this->user, $season) : null,
            'icons' => $this->icons,
        ];

        if ($full) {
            $data['favourites'] = \App\Support\PlayerStats::favourites($this->user);
            $data['rivals'] = \App\Support\TeamRecords::rivals($this->user);
            if ($season) {
                $data['progress'] = \App\Support\TeamRecords::progress($this->user, $season);
                $data['percentiles'] = \App\Support\PlayerStats::percentiles($this->user, $season,
                    ['tip_points', 'accuracy', 'exact', 'avg_tip', 'win_ratio', 'outcome_streak_best']);
            }
        }

        return $data;
    }

    /** Kadra drużyny: swoja dla każdego, cudza tylko w premium (null = zablokowane). */
    #[Computed]
    public function teamSquad(): ?array
    {
        $viewer = auth()->user();
        $allowed = $viewer && ($viewer->id === $this->user->id || \App\Support\Premium::isActive($viewer));

        return $allowed ? \App\Support\TeamSquad::for($this->user->id, $this->currentSeason) : null;
    }

    /**
     * Odznaki drużyny (App\Support\Badges): wszystkie, z postępem i zdobytym stopniem.
     *
     * @return array<string, array<string, mixed>>
     */
    #[Computed]
    public function badges(): array
    {
        return \App\Support\Badges::forUser($this->user->id);
    }

    /**
     * Wyścig o nagrody: dla każdej nagrody i ligi drużyny miejsce i wycinek tabeli wokół niej (pusto bez rozliczonej kolejki).
     *
     * @return array<string, array{label: string, icon: string, grad: string, rank: int|null, rows: list<array<string, mixed>>, leader: array<string, mixed>|null, trophy: string, url?: string}>
     */
    #[Computed]
    public function awardRace(): array
    {
        $season = \App\Support\AwardRace::season();
        if (! $season || ! \App\Support\AwardRace::data($season)['last']) {
            return [];
        }

        $team = collect(\App\Support\AwardRace::data($season)['rows'])->firstWhere('user_id', $this->user->id);
        if (! $team) {
            return [];
        }

        $tables = [];
        foreach (\App\Support\AwardRace::meta() as $key => $meta) {
            $tables[$key] = $meta + ['rows' => \App\Support\AwardRace::ranking($season, $key)];
        }

        // Król strzelców ligi drużyny.
        $competitionId = \App\Support\AwardRace::leagueOf($season, $team['team_id']);
        $competition = $competitionId ? \App\Models\Competition::find($competitionId) : null;
        if ($competition) {
            $tables['scorers'] = ['label' => __('Top scorer: :league', ['league' => \App\Support\AwardRace::leagues($season)[$competitionId]['name']]), 'icon' => 'flag', 'grad' => 'from-sky-500 to-blue-700',
                'trophy' => 'top_scorer_'.(int) $competition->leagueTier(),
                'rows' => \App\Support\AwardRace::scorers($competition)];
        }

        $out = [];
        foreach ($tables as $key => $table) {
            // Fair Play: drużyny poza klasyfikacją (rank null) nie mają miejsca.
            $table['rows'] = array_values(array_filter($table['rows'], fn ($row) => $row['rank'] !== null));
            $around = \App\Support\AwardRace::around($table['rows'], $team['team_id']);
            $mine = collect($around)->firstWhere('team_id', $team['team_id']);
            if (! $mine) {
                continue;
            }
            $out[$key] = ['label' => $table['label'], 'icon' => $table['icon'], 'grad' => $table['grad'], 'rank' => $mine['rank'], 'rows' => $around, 'leader' => $table['rows'][0],
                'trophy' => $table['trophy'] ?? $key];
        }

        // Król Sparingów: tabela Meczów Towarzyskich sezonu (rozegrane i umówione sparingi), link do wyników sparingów.
        if (\App\Support\Friendlies::on()) {
            $rows = [];
            foreach (\App\Support\Friendlies::ranking($season->id, null) as $i => $row) {
                $rows[] = ['rank' => $i + 1, 'team_id' => $row['user']->id, 'user_id' => $row['user']->id, 'bot' => false,
                    'name' => \App\Support\Friendlies::teamName($row['user']), 'value' => $row['points']];
            }
            // Blok zawsze (11.12.2026): drużyna bez sparingów widzi czołówkę tabeli i „bez sparingów” zamiast miejsca.
            $around = \App\Support\AwardRace::around($rows, $this->user->id);
            $mine = collect($around)->firstWhere('team_id', $this->user->id);
            $out['friendlies'] = ['label' => __('Friendlies champion'), 'icon' => 'trophy', 'grad' => 'from-fuchsia-700 to-purple-900', 'rank' => $mine['rank'] ?? null,
                'rows' => $mine ? $around : array_slice($rows, 0, 5), 'leader' => $rows[0] ?? null, 'trophy' => HallOfFame::FRIENDLIES,
                'url' => route('results', ['season_slug' => 'sezon-'.$season->number, 'competition_slug' => 'sparingi'])];
        }

        return $out;
    }

    #[Computed]
    public function icons(): array
    {
        return HallOfFame::iconUrls();
    }

}; ?>

<div class="flex w-full flex-col gap-6">
    {{--
        Baner drużyny (2.12.2026): herb z inicjałami, nazwa, ranga, wyświetlenia i polubienia, a pod spodem trzy kafle
        (liga, punkty Hall of Fame, miejsce wszech czasów) na całą szerokość, więc baner nie ma pustych pól.
    --}}
    @php
        $teamTitle = $user->team_name ?: $user->name;
        $initials = collect(preg_split('/\s+/u', trim($teamTitle)))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('');
    @endphp
    <section class="lech-banner relative overflow-hidden rounded-2xl px-5 py-5 text-white sm:px-7 sm:py-6">
        <div class="ui-stripes pointer-events-none absolute inset-0 opacity-50"></div>
        <div class="pointer-events-none absolute inset-0 bg-[radial-gradient(70%_90%_at_100%_0%,rgb(255_255_255/0.12),transparent_60%)]"></div>
        <div class="relative flex flex-col gap-5">
            <div class="flex flex-wrap items-center gap-4">
                {{-- Herb drużyny (App\Support\Crests) zamiast inicjałów, gdy moduł herbów jest włączony. --}}
                @if (\App\Support\Crests::enabled())
                    <x-crest :team="$user" :size="72" class="drop-shadow-lg" />
                @else
                    <span class="grid size-16 shrink-0 place-items-center rounded-2xl bg-(--club-accent) font-display text-2xl font-black text-(--club-deep) shadow-lg ring-4 ring-white/15 sm:size-20 sm:text-3xl">{{ $initials ?: '?' }}</span>
                @endif
                <div class="min-w-0 flex-1 space-y-1.5">
                    @if (\App\Support\Modules::enabled(\App\Support\Modules::HALL_OF_FAME))
                    <a href="{{ route('hall-of-fame') }}" wire:navigate class="inline-flex items-center gap-1 text-[11px] font-bold uppercase tracking-widest text-lech-200 hover:text-white">
                        <x-ui.icon name="arrow-left" variant="micro" /> {{ __('Hall of Fame') }}
                    </a>
                    @endif
                    <h1 class="truncate font-display text-2xl font-bold tracking-tight sm:text-3xl">{{ $teamTitle }}</h1>
        {{-- Ranga wspierającego (App\Support\SupporterRanks): plakietka w kolorze rangi. --}}
        @if ($supporterRank = \App\Support\SupporterRanks::forUser($user->id))
            <p><span class="supporter-name inline-flex items-center gap-1 py-0.5 text-xs font-semibold text-white" style="--sr: {{ $supporterRank->color }}">
                <x-ui.icon name="heart" variant="micro" class="size-3.5" style="color: {{ $supporterRank->color }}" />
                {{ __(':rank of LechTYPER', ['rank' => $supporterRank->name]) }}
            </span></p>
        @endif
                </div>
        {{-- Wyświetlenia i polubienia klubu. --}}
        @php
            $canLike = auth()->check() && auth()->id() !== $user->id;
        @endphp
        <div class="flex items-center gap-4 rounded-full bg-white/10 px-4 py-2 text-sm font-semibold ring-1 ring-white/15">
            <span class="inline-flex items-center gap-1.5 text-lech-100" title="{{ __('Views') }}">
                <x-ui.icon name="eye" variant="mini" class="size-5" />
                <span class="tabular-nums">{{ number_format($user->profile_views, 0, ',', ' ') }}</span>
                <span class="sr-only">{{ __('Views') }}</span>
            </span>
            @if ($canLike)
                <button type="button" wire:click="toggleLike" aria-pressed="{{ $this->likedByMe ? 'true' : 'false' }}"
                    title="{{ $this->likedByMe ? __('Unlike') : __('Like this club') }}"
                    class="inline-flex cursor-pointer items-center gap-1.5 rounded-full px-2 py-0.5 text-sky-300 transition hover:scale-105 hover:bg-white/10">
                    <x-ui.icon name="heart" :variant="$this->likedByMe ? 'solid' : 'outline'" class="size-5" />
                    <span class="tabular-nums">{{ $this->likes }}</span>
                </button>
            @else
                <span class="inline-flex items-center gap-1.5 text-sky-300" title="{{ auth()->check() ? __('Likes') : __('Log in to like') }}">
                    <x-ui.icon name="heart" variant="solid" class="size-5" />
                    <span class="tabular-nums">{{ $this->likes }}</span>
                </span>
            @endif
        </div>
        {{-- Właściciel: szybkie przejście do nazwy i herbu (zakładka „Ustawienia”, 15.12.2026) --}}
        @if (auth()->id() === $user->id)
            <button type="button" wire:click="$set('tab', 'ustawienia')"
                class="inline-flex items-center gap-1.5 rounded-full bg-(--club-accent) px-4 py-2 text-sm font-bold text-(--club-deep) shadow transition hover:-translate-y-0.5">
                <x-ui.icon name="pencil-square" variant="mini" class="size-5" />{{ __('Edit name and crest') }}
            </button>
        @endif
        {{-- Wiadomość do gracza (App\Support\DirectMessages): zakładka „Gracze” na stronie Wiadomości. --}}
        @if ($canLike)
            <a href="{{ route('messages', ['skrzynka' => 'gracze', 'gracz' => $user->id]) }}" wire:navigate
                class="inline-flex items-center gap-1.5 rounded-full bg-white/10 px-4 py-2 text-sm font-semibold ring-1 ring-white/15 transition hover:bg-white/20">
                <x-ui.icon name="envelope" variant="mini" class="size-5" />{{ __('Write') }}
            </a>
        @endif

            </div>

            <div class="grid gap-2 sm:grid-cols-3">
                {{-- Aktualna liga zespołu (z listy sezonu), link do tabeli --}}
                <div class="rounded-xl bg-white/[0.08] px-4 py-3 ring-1 ring-white/10">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-lech-200">{{ $this->currentSeason ? __('League') . ' · ' . $this->currentSeason->title : __('League') }}</p>
                    @if ($this->currentLeague)
                        @if ($this->currentLeague['url'])
                            <a href="{{ $this->currentLeague['url'] }}" wire:navigate class="mt-1 inline-flex items-center gap-1 font-display text-2xl font-bold hover:underline">{{ $this->currentLeague['label'] }}<x-ui.icon name="arrow-right" variant="micro" class="size-4 opacity-70" /></a>
                        @else
                            <p class="mt-1 font-display text-2xl font-bold">{{ $this->currentLeague['label'] }}</p>
                        @endif
                    @else
                        <p class="mt-1 text-base font-semibold text-lech-100">{{ __('Not on the season list') }}</p>
                    @endif
                </div>
                <div class="rounded-xl bg-white/[0.08] px-4 py-3 ring-1 ring-white/10">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-lech-200">{{ __('Hall of Fame points') }}</p>
                    <p class="mt-1 font-display text-2xl font-bold tabular-nums text-(--club-accent)">{{ \App\Support\HallOfFame::format($this->total) }}</p>
                </div>
                <div class="rounded-xl bg-white/[0.08] px-4 py-3 ring-1 ring-white/10">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-lech-200">{{ __('All-time rank') }}</p>
                    <p class="mt-1 font-display text-2xl font-bold tabular-nums">{{ $this->rank ? $this->rank . '.' : '—' }}</p>
                </div>
            </div>
        </div>
    </section>

    {{-- Zakładki: przegląd zespołu i kadra --}}
    @php
        // Zakładka „Nagrody” tylko przy włączonym module wyścigu o nagrody (Modules::AWARDS).
        $profileTabs = array_filter(['kadra' => [__('Roster'), 'user-group'], 'przeglad' => [__('Overview'), 'home'], 'wyniki' => [__('Results'), 'trophy'], 'statystyki' => [__('Statistics'), 'chart-bar'], 'nagrody' => [__('Awards'), 'trophy'], 'odznaki' => [__('Badges'), 'check-badge']],
            fn ($key) => $key !== 'nagrody' || \App\Support\Modules::enabled(\App\Support\Modules::AWARDS), ARRAY_FILTER_USE_KEY);
        $ownTeam = auth()->id() === $user->id;
        if ($ownTeam) {
            $profileTabs['ustawienia'] = [__('Settings'), 'pencil-square'];
        }
    @endphp
    <div @class(['grid gap-1 rounded-2xl border border-ui-line bg-ui-raised p-1', 'grid-cols-4 sm:grid-cols-7' => count($profileTabs) === 7, 'grid-cols-3 sm:grid-cols-6' => count($profileTabs) === 6, 'grid-cols-5' => count($profileTabs) === 5, 'grid-cols-4' => count($profileTabs) === 4, 'grid-cols-3' => count($profileTabs) === 3]) role="tablist">
        @foreach ($profileTabs as $tabKey => [$tabLabel, $tabIcon])
            <button type="button" role="tab" wire:click="$set('tab', '{{ $tabKey }}')" aria-selected="{{ $tab === $tabKey ? 'true' : 'false' }}"
                @class(['inline-flex min-w-0 flex-col items-center justify-center gap-1 rounded-xl px-2 py-2 text-xs font-bold transition sm:flex-row sm:gap-2 sm:px-4 sm:text-sm', 'bg-club text-club-ink shadow' => $tab === $tabKey, 'text-ui-muted hover:bg-ui-surface hover:text-ui-ink' => $tab !== $tabKey])>
                <x-ui.icon :name="$tabIcon" variant="micro" /> {{ $tabLabel }}
            </button>
        @endforeach
    </div>

    @if ($tab === 'ustawienia' && $ownTeam)
        {{-- Nazwa drużyny i herb w „Moim klubie” (15.12.2026) --}}
        <div class="grid gap-6 lg:grid-cols-2 lg:items-start">
            <x-ui.card class="space-y-4">
                <x-ui.heading size="lg">{{ __('Team name') }}</x-ui.heading>
                <livewire:pages::settings.team />
            </x-ui.card>
            @if (\App\Support\Crests::enabled())
                <x-ui.card class="space-y-4">
                    <livewire:pages::settings.crest-editor />
                </x-ui.card>
            @endif
            {{-- Trofeum zastępcze w pustej gablocie (16.12.2026): gracz może je ukryć --}}
            @if (\App\Models\CabinetPlaceholder::active())
                <x-ui.card class="space-y-3">
                    <x-ui.heading size="lg">{{ __('Trophy cabinet') }}</x-ui.heading>
                    <label class="flex items-start gap-3 text-sm">
                        <input type="checkbox" wire:model.live="showStandIn" class="mt-0.5 size-4 rounded accent-(--club-primary)">
                        <span>
                            <span class="font-semibold">{{ __('Show “:name” in an empty cabinet', ['name' => \App\Models\CabinetPlaceholder::active()->label]) }}</span>
                            <span class="block text-ui-muted">{{ __('It disappears anyway once your team wins its first trophy.') }}</span>
                        </span>
                    </label>
                </x-ui.card>
            @endif
        </div>
    @elseif ($tab === 'wyniki')
        @include('partials.competition-matches', ['competitions' => $this->teamCompetitions, 'teamName' => $user->team_name ?: $user->name, 'teamUser' => $user])
    @elseif ($tab === 'statystyki')
        @include('partials.team-stats', ['stats' => $this->teamStats, 'teamName' => $user->team_name ?: $user->name])
    @elseif ($tab === 'odznaki')
        @include('partials.team-badges', ['badges' => $this->badges, 'teamName' => $user->team_name ?: $user->name, 'teamUser' => $user])
    @elseif ($tab === 'nagrody' && \App\Support\Modules::enabled(\App\Support\Modules::AWARDS))
        {{-- Trofea drużyny nad wyścigiem o nagrody sezonu (16.12.2026) --}}
        @include('partials.team-cabinet', ['cabinet' => $this->cabinet, 'icons' => $this->icons, 'standIn' => ! $user->hide_stand_in, 'teamUser' => $user])
        @include('partials.team-awards', ['race' => $this->awardRace, 'teamName' => $user->team_name ?: $user->name, 'mine' => auth()->id() === $user->id])
    @elseif ($tab !== 'przeglad')
        @if ($this->teamSquad)
            @include('partials.team-squad', ['squad' => $this->teamSquad, 'teamName' => $user->team_name ?: $user->name])
        @else
            <x-premium-lock :title="__('Team squad')" :text="__('Your own squad is always free here. With premium you also see the squads of other teams: their players, form and statistics season by season.')" />
        @endif
    @else

    {{-- Bilans sparingów (gdy zespół jakiś rozegrał) --}}
    @if (\App\Support\Friendlies::on() && $this->friendlyRecord['played'] > 0)
        <x-ui.card class="flex items-center justify-between gap-3">
            <span class="font-semibold">{{ __('Friendlies') }}</span>
            <span class="text-sm text-ui-muted">
                {{ __(':won W · :drawn D · :lost L', $this->friendlyRecord) }}
            </span>
        </x-ui.card>
    @endif

    {{-- Sezon w liczbach (dla każdego, 09.12.2026) --}}
    @if (($wrap = $this->seasonWrap) && $wrap['played'] > 0)
        @include('partials.season-wrap', ['wrap' => $wrap, 'team' => $user, 'season' => $this->currentSeason, 'seasonTitle' => $this->currentSeason?->title, 'title' => $wrap['finished'] ? __('Season summary') : __('Season in numbers')])
    @endif

    {{-- Podsumowanie zakończonego sezonu (2.4.122), dopóki nowy sezon się rozkręca --}}
    @if (($summary = $this->summaryWrap) && $summary['played'] > 0)
        @include('partials.season-wrap', ['wrap' => $summary, 'team' => $user, 'season' => $this->summarySeason, 'seasonTitle' => $this->summarySeason?->title, 'title' => __('Season summary')])
    @endif

    {{-- Rozgrywki w bieżącym sezonie: miejsce albo odpadnięcie, kliknięcie otwiera wyniki z wyróżnionym zespołem --}}
    @if (count($this->seasonCompetitions) > 0)
        <x-ui.card data-share-target class="space-y-4">
            <div class="flex items-center justify-between gap-2">
                <x-ui.heading size="lg">{{ __('Competitions this season') }}</x-ui.heading>
                <div class="flex items-center gap-2">
                    <x-ui.badge color="zinc">{{ $this->currentSeason->title }}</x-ui.badge>
                    <x-share-image :title="__('Competitions this season')" class="text-ui-muted" />
                </div>
            </div>
            {{-- Cztery kafle po dwa w rzędzie, trzy i mniej w jednym rzędzie --}}
            <div @class([
                'grid grid-cols-1 gap-2',
                'sm:grid-cols-2' => in_array(count($this->seasonCompetitions), [2, 4], true) || count($this->seasonCompetitions) > 4,
                'sm:grid-cols-3' => count($this->seasonCompetitions) === 3,
            ])>
                @foreach ($this->seasonCompetitions as $row)
                    <{{ $row['url'] ? 'a' : 'div' }} @if ($row['url']) href="{{ $row['url'] }}" wire:navigate @endif wire:key="sc-{{ $loop->index }}"
                        @class([
                            'flex items-center gap-3 rounded-xl border p-3 text-sm transition',
                            'hover:shadow-md' => $row['url'],
                            'border-dashed border-ui-line bg-ui-raised' => $row['missing'],
                            'border-zinc-500 bg-ui-raised' => $row['out'] && ! $row['missing'],
                            'border-lech-200 bg-lech-50/60 hover:border-lech-400 dark:border-lech-800 dark:bg-lech-950/40' => ! $row['out'],
                        ])>
                        @if (isset($this->icons[$row['trophy']]))
                            <img loading="lazy" decoding="async" src="{{ $this->icons[$row['trophy']] }}" alt="{{ $row['name'] }}" title="{{ $row['name'] }}" class="{{ $row['out'] ? 'opacity-40 grayscale' : '' }} size-10 shrink-0 object-contain">
                        @else
                            <x-ui.icon name="trophy" class="size-10 shrink-0 text-amber-500" />
                        @endif
                        <div class="min-w-0 flex-1">
                            <div class="truncate font-semibold">{{ $row['name'] }}</div>
                            <div class="{{ $row['out'] ? 'text-ui-muted' : 'text-club' }} flex items-center gap-1 text-xs font-medium">
                                @if ($row['out'])
                                    <x-ui.icon :name="$row['missing'] ? 'minus-circle' : 'x-circle'" variant="micro" />
                                @endif
                                <span class="truncate">{{ $row['status'] }}</span>
                            </div>
                        </div>
                        @if ($row['points'] !== null)
                            <span class="shrink-0 font-bold tabular-nums">{{ __(':points pts', ['points' => $row['points']]) }}</span>
                        @endif
                        @if ($row['url'])
                            <x-ui.icon name="chevron-right" variant="micro" class="shrink-0 text-zinc-400" />
                        @endif
                    </{{ $row['url'] ? 'a' : 'div' }}>
                @endforeach
            </div>
        </x-ui.card>
    @endif

    {{-- Gablota --}}
    @include('partials.team-cabinet', ['cabinet' => $this->cabinet, 'icons' => $this->icons, 'standIn' => ! $user->hide_stand_in, 'teamUser' => $user])

    {{-- Statystyki sezonu (jak zakładka Statystyki na /tips): swoje dla każdego, cudze w premium --}}
    @if ($this->currentSeason)
        <x-ui.card class="space-y-4">
            <div class="flex items-center justify-between gap-2">
                <x-ui.heading size="lg">{{ __('Statistics') }}</x-ui.heading>
                <x-ui.badge color="zinc">{{ $this->currentSeason->title }}</x-ui.badge>
            </div>
            @if ($this->seasonStats)
                @include('partials.player-stats-tiles', ['data' => $this->seasonStats, 'user' => $user])
            @else
                <x-premium-lock :title="__('Statistics')" :text="__('Your own statistics are free in My tips. With premium you also see the statistics of other players.')" />
            @endif
        </x-ui.card>
    @endif

    {{-- Historia sezonów --}}
    @include('partials.team-history', ['history' => $this->history])
    @endif
</div>
