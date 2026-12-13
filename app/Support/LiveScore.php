<?php

namespace App\Support;

use App\Actions\Results\ScoreMatchday;
use App\Enums\MatchdayStatus;
use App\Enums\PlayerPosition;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\DesignatedPlayer;
use App\Models\Fixture;
use App\Models\Friendly;
use App\Models\LechMatch;
use App\Models\MatchAppearance;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\MatchEvent;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\Tip;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Kolejka na żywo (1.12.2026): od pierwszego gwizdka do przeliczenia kolejki pojedynki i tabele liczą się tak,
 * jakby mecz Lecha skończył się teraz, a przy każdej liczbie jest zakres, co jeszcze może się stać. Nic się nie zapisuje:
 * tabele dostają wyniki tej kolejki tylko w pamięci (Standings::for z $live), a rozliczenie robi jak dotąd ScoreMatchday.
 *
 * Liczymy raz po każdej zmianie admina w protokole albo w pytaniach (touch: nowa wersja), wynik leży w cache pod numerem
 * wersji. Strony graczy co chwilę pytają tylko o numer wersji (version) i przeładowują dane, gdy się zmieni.
 *
 * Zakresy: wynik meczu Lecha może jeszcze rosnąć (każda strona do EXTRA_GOALS goli więcej), od niego zależą typ i czyste
 * konta; pytania bez rozstrzygnięcia mogą dodać swoje trafienia albo (pudło) wyzerować bonus swojej strony. Gole i asysty
 * wystawionych zawodników są pewne od wpisu, a kolejnych nie przewidujemy (każdy nowy gol podnosi zakres).
 * Po etapie „koniec meczu” wynik Lecha i czyste konta są już pewne.
 */
final class LiveScore
{
    /** Etapy meczu w protokole (matchdays.live_phase). */
    public const PHASES = ['first_half', 'half_time', 'second_half', 'extra_time', 'full_time'];

    /** O tyle goli więcej na stronę sprawdzamy możliwe końcowe wyniki meczu Lecha. */
    public const EXTRA_GOALS = 6;

    /** Jak długo trzymamy policzony stan jednej wersji. */
    private const TTL = 6 * 3600;

    /** Czy kolejka jest teraz na żywo: po pierwszym gwizdku, przed przeliczeniem, w aktywnym sezonie. */
    public static function isLive(?Matchday $matchday): bool
    {
        return $matchday !== null
            // Kolejka bez relacji na żywo (przełącznik w protokole): wyniki dopiero po przeliczeniu.
            && ! $matchday->live_disabled
            && $matchday->status === MatchdayStatus::Planned
            && $matchday->kickoff_at !== null
            && $matchday->kickoff_at->lte(now())
            && $matchday->season instanceof Season
            && $matchday->season->status === SeasonStatus::Active;
    }

    /** Kolejka sezonu, która jest teraz na żywo (pierwsza po gwizdku i bez przeliczenia). */
    public static function current(int $seasonId): ?Matchday
    {
        $matchday = Matchday::where('season_id', $seasonId)
            ->where('status', MatchdayStatus::Planned->value)
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '<=', now())
            ->orderBy('number')
            ->first();

        return self::isLive($matchday) ? $matchday : null;
    }

    public static function version(Matchday|int $matchday): int
    {
        return (int) Cache::get(self::key($matchday, 'v'), 0);
    }

    /** Po zmianie w protokole albo w pytaniach: nowa wersja, strony graczy przeładują dane, a wykresy szans dostają punkt. */
    public static function touch(Matchday|int $matchday): void
    {
        Cache::forever(self::key($matchday, 'v'), self::version($matchday) + 1);
        Cache::forever(self::key($matchday, 'at'), now()->getTimestamp());
        // Punkt na wykresie szans dla każdego pojedynku od razu po zmianie (po wysłaniu odpowiedzi adminowi).
        $id = $matchday instanceof Matchday ? $matchday->id : $matchday;
        \Illuminate\Support\defer(function () use ($id): void {
            try {
                LiveTeam::trackAll($id);
            } catch (\Throwable $e) {
                report($e);
            }
            // Pliki JSON dla Studia i strony wyników (LiveFeed): liczone raz, oglądający tylko je pobierają.
            LiveFeed::publishSafely($id);
        });
    }

    /** Chwila ostatniej zmiany admina (do „ostatni wpis 2 min temu”). */
    public static function updatedAt(Matchday|int $matchday): ?Carbon
    {
        $at = Cache::get(self::key($matchday, 'at'));

        return $at ? Carbon::createFromTimestamp((int) $at) : null;
    }

    /** Przerwa trwa tyle minut: po tym czasie od kliknięcia „Przerwa” druga połowa rusza sama. */
    public const HALF_TIME_MINUTES = 15;

    /**
     * Etap meczu w protokole (08.12.2026): zapisujemy chwilę kliknięcia, żeby minuta i etap nie rozjeżdżały się
     * przez doliczony czas. „auto” czyści wybór i czasy (etap znowu z zegara od pierwszego gwizdka).
     * Kliknięcie wcześniejszego etapu (poprawka pomyłki) usuwa czasy etapów po nim.
     */
    public static function setPhase(Matchday $matchday, string $phase): void
    {
        if (! in_array($phase, self::PHASES, true)) {
            $matchday->update(['live_phase' => null, 'live_phase_times' => null]);

            return;
        }
        $index = array_search($phase, self::PHASES, true);
        $times = array_filter(
            (array) ($matchday->live_phase_times ?? []),
            fn ($at, $key) => is_string($key) && in_array($key, self::PHASES, true) && array_search($key, self::PHASES, true) < $index,
            ARRAY_FILTER_USE_BOTH,
        );
        $times[$phase] = now()->getTimestamp();
        $matchday->update(['live_phase' => $phase, 'live_phase_times' => $times]);
    }

    /**
     * Chwile kliknięcia etapów (etap => czas).
     *
     * @return array<string, CarbonInterface>
     */
    public static function phaseTimes(Matchday $matchday): array
    {
        $out = [];
        foreach ((array) ($matchday->live_phase_times ?? []) as $phase => $at) {
            if (is_string($phase) && is_numeric($at)) {
                $out[$phase] = Carbon::createFromTimestamp((int) $at);
            }
        }

        return $out;
    }

    /**
     * Etap meczu teraz. „Koniec meczu” i „Dogrywka” z protokołu obowiązują zawsze. Poza tym liczy się ostatni kliknięty
     * etap z jego czasem: po „Przerwie” druga połowa rusza sama po HALF_TIME_MINUTES minutach, a „1. połowa” (opóźniony
     * mecz) przesuwa zegar na chwilę kliknięcia. Bez kliknięć zegar od pierwszego gwizdka: do 48. minuty pierwsza
     * połowa, do 63. przerwa, potem druga połowa, a przy zaznaczonej dogrywce po 49 minutach drugiej połowy dogrywka.
     */
    public static function phase(Matchday $matchday): string
    {
        $manual = $matchday->live_phase;
        if ($manual === 'full_time' || $manual === 'extra_time') {
            return $manual;
        }
        $times = self::phaseTimes($matchday);
        // Etap ustawiony ręcznie przed zapisywaniem czasów (stare kolejki): obowiązuje jak dotąd.
        if (in_array($manual, self::PHASES, true) && ! isset($times[$manual])) {
            return (string) $manual;
        }
        $second = self::secondHalfStart($matchday, $times);
        if ($second === null) {
            return 'first_half';
        }
        if ($second->gt(now())) {
            $halfTime = $times['half_time'] ?? $second->copy()->subMinutes(self::HALF_TIME_MINUTES);

            return isset($times['half_time']) || $halfTime->lte(now()) ? 'half_time' : 'first_half';
        }
        $extra = $matchday->lechMatch instanceof LechMatch && $matchday->lechMatch->extra_time;

        return $extra && $second->diffInMinutes(now(), false) >= 49 ? 'extra_time' : 'second_half';
    }

    /**
     * Początek drugiej połowy: kliknięta „2. połowa”, albo HALF_TIME_MINUTES po kliknięciu „Przerwy”,
     * albo 63 minuty od pierwszego gwizdka (kliknięta „1. połowa” zastępuje godzinę meczu).
     *
     * @param  array<string, CarbonInterface>  $times
     */
    private static function secondHalfStart(Matchday $matchday, array $times): ?CarbonInterface
    {
        if (isset($times['second_half'])) {
            return $times['second_half'];
        }
        if (isset($times['half_time'])) {
            return $times['half_time']->copy()->addMinutes(self::HALF_TIME_MINUTES);
        }
        $start = $times['first_half'] ?? $matchday->kickoff_at;

        return $start?->copy()->addMinutes(63);
    }

    /**
     * Minuta meczu do napisu („67'”, „45+2'”, „90+4'”) jako dane dla zegara w przeglądarce (komponent x-live-minute):
     * od kiedy liczyć (from), od jakiej minuty (base) i do jakiej bez doliczonego czasu (cap). Null w przerwie,
     * dogrywce i po końcu meczu.
     *
     * @return array{from: int, base: int, cap: int}|null
     */
    public static function clock(Matchday $matchday): ?array
    {
        $phase = self::phase($matchday);
        $times = self::phaseTimes($matchday);
        if ($phase === 'first_half') {
            $start = $times['first_half'] ?? $matchday->kickoff_at;

            return $start ? ['from' => $start->getTimestamp(), 'base' => 1, 'cap' => 45] : null;
        }
        if ($phase === 'second_half' && in_array($matchday->live_phase, [null, 'first_half', 'half_time', 'second_half'], true)) {
            if (in_array($matchday->live_phase, self::PHASES, true) && ! isset($times[$matchday->live_phase])) {
                return null;
            }
            $second = self::secondHalfStart($matchday, $times);

            return $second ? ['from' => $second->getTimestamp(), 'base' => 46, 'cap' => 90] : null;
        }

        return null;
    }

    /** Minuta meczu teraz jako napis (bez zegara w przeglądarce), np. w panelu admina. */
    public static function minuteLabel(Matchday $matchday): ?string
    {
        $clock = self::clock($matchday);
        if ($clock === null) {
            return null;
        }
        $minute = $clock['base'] + intdiv(max(0, now()->getTimestamp() - $clock['from']), 60);

        return $minute > $clock['cap'] ? $clock['cap'].'+'.($minute - $clock['cap'])."'" : $minute."'";
    }

    /** Etykieta etapu meczu. */
    public static function phaseLabel(?string $phase): string
    {
        return match ($phase) {
            'half_time' => __('Half-time'),
            'second_half' => __('2nd half'),
            'extra_time' => __('Extra time'),
            'full_time' => __('Full time'),
            default => __('1st half'),
        };
    }

    /**
     * Stan kolejki na żywo (z cache dla bieżącej wersji).
     *
     * @return array<string, mixed>
     */
    public static function snapshot(Matchday $matchday): array
    {
        /** @var array<string, mixed> $snapshot */
        $snapshot = Cache::remember(self::key($matchday, 'snap.'.self::version($matchday)), self::TTL, fn () => self::compute($matchday));
        // Etap płynie z zegarem, więc nie siedzi w pamięci podręcznej wersji.
        $snapshot['phase'] = self::phase($matchday);

        return $snapshot;
    }

    /**
     * Wyniki meczów kolejki na żywo w jednych rozgrywkach, do tabeli (Standings::for, parametr $live).
     *
     * @return list<array{round: int, home_entry_id: int, away_entry_id: int|null, home_goals: int, away_goals: int}>
     */
    public static function tableFixtures(Matchday $matchday, Competition $competition): array
    {
        $snapshot = self::snapshot($matchday);
        $out = [];
        foreach ($snapshot['fixtures'] as $fixture) {
            if ($fixture['competition_id'] === $competition->id) {
                $out[] = [
                    'round' => $matchday->number,
                    'home_entry_id' => $fixture['home_entry_id'],
                    'away_entry_id' => $fixture['away_entry_id'],
                    'home_goals' => $fixture['home']['now'],
                    'away_goals' => $fixture['away']['now'],
                ];
            }
        }

        return $out;
    }

    /**
     * Pełne przeliczenie stanu na żywo (bez zapisu wyników; boty dostają typ i skład raz, jak przy rozliczeniu).
     *
     * @return array<string, mixed>
     */
    public static function compute(Matchday $matchday): array
    {
        $lech = (int) ($matchday->lech_goals ?? 0);
        $opponent = (int) ($matchday->opponent_goals ?? 0);
        $final = $matchday->live_phase === 'full_time';
        $finals = self::finals($lech, $opponent, $final);

        $teams = SeasonTeam::where('season_id', $matchday->season_id)->get(['id', 'user_id', 'bot_id'])->keyBy('id');
        $competitions = Competition::where('season_id', $matchday->season_id)->get()->keyBy('id');
        $entries = CompetitionEntry::whereIn('competition_id', $competitions->keys())
            ->get(['id', 'competition_id', 'season_team_id', 'eliminated_round'])
            ->keyBy('id');

        // W których typach rozgrywek gra zespół w tej kolejce (jak ScoreMatchday).
        $setsOfTeam = [];
        foreach ($entries as $entry) {
            if ($entry->eliminated_round !== null && $entry->eliminated_round < $matchday->number) {
                continue;
            }
            $setsOfTeam[$entry->season_team_id][$competitions[$entry->competition_id]->type->scoreSet()->value] = true;
        }

        // Sparingi botów (Support\FriendlyPairing): bot gra też w typie sparingu.
        $botTeamOf = $teams->whereNotNull('bot_id')->pluck('id', 'bot_id');
        foreach (Friendlies::botSets($matchday) as $botId => $sets) {
            foreach (isset($botTeamOf[$botId]) ? $sets : [] as $set) {
                $setsOfTeam[(int) $botTeamOf[$botId]][$set] = true;
            }
        }

        // Boty: losowy typ i skład raz na kolejkę (te same przy rozliczeniu).
        $botTeams = $teams->filter(fn (SeasonTeam $t) => $t->user_id === null && $t->bot_id !== null && isset($setsOfTeam[$t->id]));
        $botTips = $botTeams->isEmpty() ? [] : app(ScoreMatchday::class)->botTips($matchday, $botTeams->keys()->all());
        // Boty spoza listy sezonu w sparingach (13.12.2026) też wystawiają skład (te same przy rozliczeniu).
        $outsideBots = array_diff_key(Friendlies::botSets($matchday), $botTeamOf->all());
        if (($botTeams->isNotEmpty() || $outsideBots !== []) && ! DesignatedPlayer::where('matchday_id', $matchday->id)->whereNotNull('bot_id')->exists()) {
            $setsOfBot = $outsideBots;
            foreach ($botTeams as $team) {
                $setsOfBot[(int) $team->bot_id] = array_keys($setsOfTeam[$team->id]);
            }
            Squad::pickForBots($matchday, $setsOfBot);
        }

        // Ile meczów klub gra w kolejce w typie rozgrywek: wybory w typie bez meczu nic nie dają.
        $roundFixtures = Fixture::whereIn('competition_id', $competitions->keys())->where('round', $matchday->number)
            ->whereNotNull('home_entry_id')->get();
        $matchesOf = [];
        foreach ($roundFixtures as $fixture) {
            if ($fixture->away_entry_id === null && ! $fixture->isBye()) {
                continue;
            }
            $set = $competitions[$fixture->competition_id]->type->scoreSet()->value;
            foreach ([$fixture->home_entry_id, $fixture->away_entry_id] as $entryId) {
                $team = $entryId !== null && isset($entries[$entryId]) ? $teams->get($entries[$entryId]->season_team_id) : null;
                if ($team !== null) {
                    $club = Squad::clubKey($team->user_id, $team->bot_id);
                    $matchesOf[$club][$set] = ($matchesOf[$club][$set] ?? 0) + 1;
                }
            }
        }
        foreach (Friendlies::matchesOf($matchday) as $club => $sets) {
            foreach ($sets as $set => $count) {
                $matchesOf[$club][$set] = ($matchesOf[$club][$set] ?? 0) + $count;
            }
        }

        $lineups = self::lineups($matchday, $matchesOf);
        $tips = Tip::where('matchday_id', $matchday->id)->get()->keyBy('user_id');
        $questions = Questions::bonusesFor($matchday);

        // Strona pojedynku: klub w typie rozgrywek (liczona raz, potrzebna w meczach i sparingach).
        $sides = [];
        // $friendly: strona sparingu, bez pytań (13.12.2026, w sparingach pytania nie są aktywne).
        $side = function (?int $userId, ?int $botId, ?int $teamId, string $set, bool $friendly = false) use (&$sides, $finals, $lineups, $tips, $botTips, $questions, $opponent, $final, $matchday): string {
            $club = Squad::clubKey($userId, $botId);
            $key = $club.'|'.$set;
            if (! isset($sides[$key])) {
                $tip = $userId !== null ? $tips->get($userId) : ($teamId !== null ? ($botTips[$teamId] ?? null) : null);
                // Bot spoza listy sezonu w sparingu (13.12.2026): stały losowy typ (Friendlies::botTip).
                $pair = $tip ? [(int) $tip->lech_goals, (int) $tip->opponent_goals] : ($userId === null && $teamId === null && $botId !== null ? Friendlies::botTip($matchday, $botId) : null);
                $sides[$key] = self::side(
                    $pair,
                    $lineups[$club][$set] ?? null,
                    $userId !== null && ! $friendly ? ($questions[$userId][$set] ?? null) : null,
                    $finals,
                    $opponent,
                    $final,
                );
            }

            return $key;
        };

        $fixtures = [];
        foreach ($roundFixtures as $fixture) {
            $set = $competitions[$fixture->competition_id]->type->scoreSet()->value;
            $home = isset($entries[$fixture->home_entry_id]) ? $teams->get($entries[$fixture->home_entry_id]->season_team_id) : null;
            if ($home === null) {
                continue;
            }
            $homeKey = $side($home->user_id, $home->bot_id, $home->id, $set);

            if ($fixture->isBye()) {
                // Wirtualny rywal (Lech Poznań): bramki Lecha z meczu (plus samobóje gracza) minus obrona gracza.
                $fixtures[$fixture->id] = self::fixture($sides[$homeKey], null, $finals) + [
                    'competition_id' => $fixture->competition_id, 'home_entry_id' => (int) $fixture->home_entry_id, 'away_entry_id' => null,
                    'home_key' => $homeKey, 'away_key' => null,
                ];
            } elseif ($fixture->away_entry_id !== null && isset($entries[$fixture->away_entry_id])) {
                $away = $teams->get($entries[$fixture->away_entry_id]->season_team_id);
                if ($away === null) {
                    continue;
                }
                $awayKey = $side($away->user_id, $away->bot_id, $away->id, $set);
                $fixtures[$fixture->id] = self::fixture($sides[$homeKey], $sides[$awayKey], $finals) + [
                    'competition_id' => $fixture->competition_id, 'home_entry_id' => (int) $fixture->home_entry_id, 'away_entry_id' => (int) $fixture->away_entry_id,
                    'home_key' => $homeKey, 'away_key' => $awayKey,
                ];
            }
        }

        $friendlies = [];
        if (Friendlies::on()) {
            foreach (Friendly::where('matchday_id', $matchday->id)->where('status', Friendly::ACCEPTED)
                ->where(fn ($q) => $q->whereNotNull('opponent_id')->orWhereNotNull('opponent_bot_id'))->get() as $friendly) {
                $a = $side($friendly->challenger_id, null, null, (string) $friendly->challenger_set, true);
                $b = $friendly->opponent_bot_id !== null
                    ? $side(null, (int) $friendly->opponent_bot_id, isset($botTeamOf[$friendly->opponent_bot_id]) ? (int) $botTeamOf[$friendly->opponent_bot_id] : null, (string) $friendly->opponent_set, true)
                    : $side((int) $friendly->opponent_id, null, null, (string) $friendly->opponent_set, true);
                $friendlies[$friendly->id] = self::fixture($sides[$a], $sides[$b], $finals) + ['home_key' => $a, 'away_key' => $b];
            }
        }

        // Bez list wyników końcowych: do cache idą tylko liczby do pokazania.
        foreach ($sides as &$row) {
            unset($row['by_final']);
        }
        unset($row);

        return [
            'score' => [$lech, $opponent],
            'opponent' => (string) $matchday->opponent,
            // Do wyświetlania wyniku w kolejności gospodarz:gość ('score' zostaje z perspektywy Lecha).
            'is_home' => (bool) $matchday->is_home,
            'phase' => $matchday->live_phase,
            'sides' => $sides,
            'fixtures' => $fixtures,
            'friendlies' => $friendlies,
            'progress' => self::progress($matchday, $final),
        ];
    }

    /**
     * Możliwe końcowe wyniki meczu Lecha: [gole Lecha, gole rywala], pierwszy to wynik teraz.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function finals(int $lech, int $opponent, bool $final = false): array
    {
        $out = [[$lech, $opponent]];
        if ($final) {
            return $out;
        }
        for ($l = $lech; $l <= $lech + self::EXTRA_GOALS; $l++) {
            for ($o = $opponent; $o <= $opponent + self::EXTRA_GOALS; $o++) {
                if ($l !== $lech || $o !== $opponent) {
                    $out[] = [$l, $o];
                }
            }
        }

        return $out;
    }

    /**
     * Dorobek wystawionych zawodników klubów na żywo: klub => typ => atak, czyste konta, samobóje i kto punktował.
     *
     * @param  array<string, array<string, int>>  $matchesOf
     * @return array<string, array<string, array{attack: int, clean: int, own_goals: int, keepers: int, players: list<array{name: string, goals: int, assists: int, clean: bool}>}>>
     */
    private static function lineups(Matchday $matchday, array $matchesOf): array
    {
        Squad::forget();
        $report = Squad::report($matchday);
        $picks = DesignatedPlayer::with('player:id,name,position,is_academy')->where('matchday_id', $matchday->id)->get();
        if ($picks->isEmpty()) {
            return [];
        }

        $locks = Squad::locksForClubs(
            $matchday,
            $picks->pluck('user_id')->filter()->unique()->values()->all(),
            $picks->pluck('bot_id')->filter()->unique()->values()->all(),
        );

        $out = [];
        foreach ($picks as $pick) {
            $club = Squad::clubKey($pick->user_id, $pick->bot_id);
            $set = $pick->score_set->value;
            $row = $out[$club][$set] ?? ['attack' => 0, 'clean' => 0, 'own_goals' => 0, 'keepers' => 0, 'players' => []];
            $values = Squad::pickValues($pick, $report, $locks[$club][$pick->lech_player_id] ?? null, $matchday);

            if ($values['counted'] && ($matchesOf[$club][$set] ?? 0) > 0) {
                $row['attack'] += $values['attack'];
                $row['clean'] += $values['defense'];
                $row['own_goals'] += $values['own_goals'];
                // Bramkarz i obrońca na boisku: ich czyste konto przepada z pierwszym straconym golem.
                $defensive = in_array($pick->player?->position, [PlayerPosition::Goalkeeper, PlayerPosition::Defender], true);
                if ($defensive && $values['clean_sheet'] !== null) {
                    $row['keepers']++;
                }
                if ($values['attack'] > 0 || $values['defense'] > 0) {
                    $row['players'][] = [
                        'name' => (string) $pick->player?->name,
                        'goals' => $values['goals'],
                        'assists' => $values['assists'],
                        'clean' => $values['defense'] > 0,
                    ];
                }
            }
            $out[$club][$set] = $row;
        }

        return $out;
    }

    /**
     * Jedna strona pojedynku: każda pozycja ze stanem teraz i zakresem (min–max), a do liczenia meczów wartości
     * dla każdego możliwego końcowego wyniku (by_final).
     *
     * @param  array{0: int, 1: int}|null  $tip
     * @param  array<string, mixed>|null  $lineup
     * @param  array<string, bool|int>|null  $bonus
     * @param  list<array{0: int, 1: int}>  $finals
     * @return array<string, mixed>
     */
    public static function side(?array $tip, ?array $lineup, ?array $bonus, array $finals, int $opponentGoals, bool $final): array
    {
        $tipPoints = array_map(fn (array $f) => $tip ? Scoring::tip($tip[0], $tip[1], $f[0], $f[1])['points'] : 0, $finals);
        $players = (int) ($lineup['attack'] ?? 0);
        $cleanNow = (int) ($lineup['clean'] ?? 0);
        // Czyste konto zostaje tylko przy wyniku, w którym rywal Lecha nie strzeli już gola.
        $clean = array_map(fn (array $f) => $f[1] === 0 ? $cleanNow : 0, $finals);

        $qa = self::questionRange($bonus, 'attack');
        $qd = self::questionRange($bonus, 'defense');

        $byFinal = [];
        foreach ($finals as $i => $f) {
            $byFinal[$i] = [
                'a' => [$tipPoints[$i] + $players + $qa['min'], $tipPoints[$i] + $players + $qa['now'], $tipPoints[$i] + $players + $qa['max']],
                'd' => [$clean[$i] + $qd['min'], $clean[$i] + $qd['now'], $clean[$i] + $qd['max']],
            ];
        }

        $keepers = (int) ($lineup['keepers'] ?? 0);
        $cleanState = match (true) {
            $keepers === 0 && $cleanNow === 0 => 'none',
            $opponentGoals > 0 => 'lost',
            $final => 'sure',
            default => 'open',
        };

        return [
            'has_tip' => $tip !== null,
            'tip_score' => $tip,
            'tip' => self::range($tipPoints) + ['state' => $final ? 'sure' : 'now'],
            'players' => ['now' => $players, 'min' => $players, 'max' => $players, 'state' => $players > 0 ? 'sure' : 'none', 'list' => $lineup['players'] ?? []],
            'qa' => $qa,
            'clean' => self::range($clean) + ['state' => $cleanState],
            'qd' => $qd,
            'attack' => self::range(array_map(fn ($r) => $r['a'][1], $byFinal), array_map(fn ($r) => $r['a'][0], $byFinal), array_map(fn ($r) => $r['a'][2], $byFinal)),
            'defense' => self::range(array_map(fn ($r) => $r['d'][1], $byFinal), array_map(fn ($r) => $r['d'][0], $byFinal), array_map(fn ($r) => $r['d'][2], $byFinal)),
            'own_goals' => (int) ($lineup['own_goals'] ?? 0),
            'by_final' => $byFinal,
        ];
    }

    /**
     * Bonus z pytań jednej strony: teraz (trafione, bez pudła), najmniej (otwarte pytanie może wyzerować) i najwięcej
     * (wszystkie otwarte trafione). Stan: none (brak odpowiedzi), lost (pudło), sure (wszystko rozstrzygnięte), open.
     *
     * @param  array<string, bool|int>|null  $bonus
     * @return array{now: int, min: int, max: int, state: string, hits: int, open: int}
     */
    public static function questionRange(?array $bonus, string $side): array
    {
        $missed = (bool) ($bonus[$side.'_missed'] ?? false);
        $hits = (int) ($bonus[$side] ?? 0);
        $open = (int) ($bonus[$side.'_open'] ?? 0);

        if ($missed) {
            return ['now' => 0, 'min' => 0, 'max' => 0, 'state' => 'lost', 'hits' => 0, 'open' => $open];
        }

        return [
            'now' => $hits,
            'min' => $open > 0 ? 0 : $hits,
            'max' => $hits + $open,
            'state' => match (true) {
                $open > 0 => 'open',
                $hits > 0 => 'sure',
                default => 'none',
            },
            'hits' => $hits,
            'open' => $open,
        ];
    }

    /**
     * Mecz dwóch stron (albo strony z wirtualnym Lechem, $away = null): bramki teraz i zakres, najgorszy i najlepszy
     * wynik dla gospodarza oraz czy wynik jest już przesądzony.
     *
     * @param  array<string, mixed>  $home
     * @param  array<string, mixed>|null  $away
     * @param  list<array{0: int, 1: int}>  $finals
     * @return array<string, mixed>
     */
    public static function fixture(array $home, ?array $away, array $finals): array
    {
        $homeGoals = [];
        $awayGoals = [];
        $worst = null;
        $best = null;

        foreach ($finals as $i => $f) {
            $h = $home['by_final'][$i];
            if ($away === null) {
                $lech = $f[0] + $home['own_goals'];
                $hg = [Scoring::goals($h['a'][0], 0), Scoring::goals($h['a'][1], 0), Scoring::goals($h['a'][2], 0)];
                $ag = [Scoring::goals($lech, $h['d'][2]), Scoring::goals($lech, $h['d'][1]), Scoring::goals($lech, $h['d'][0])];
            } else {
                $a = $away['by_final'][$i];
                $hg = [
                    Scoring::goals($h['a'][0] + $away['own_goals'], $a['d'][2]),
                    Scoring::goals($h['a'][1] + $away['own_goals'], $a['d'][1]),
                    Scoring::goals($h['a'][2] + $away['own_goals'], $a['d'][0]),
                ];
                $ag = [
                    Scoring::goals($a['a'][0] + $home['own_goals'], $h['d'][2]),
                    Scoring::goals($a['a'][1] + $home['own_goals'], $h['d'][1]),
                    Scoring::goals($a['a'][2] + $home['own_goals'], $h['d'][0]),
                ];
            }
            $homeGoals[] = $hg;
            $awayGoals[] = $ag;
            if ($worst === null || $hg[0] - $ag[2] < $worst[0] - $worst[1]) {
                $worst = [$hg[0], $ag[2]];
            }
            if ($best === null || $hg[2] - $ag[0] > $best[0] - $best[1]) {
                $best = [$hg[2], $ag[0]];
            }
        }

        $homeRange = self::range(array_column($homeGoals, 1), array_column($homeGoals, 0), array_column($homeGoals, 2));
        $awayRange = self::range(array_column($awayGoals, 1), array_column($awayGoals, 0), array_column($awayGoals, 2));

        return [
            'home' => $homeRange,
            'away' => $awayRange,
            'worst' => $worst ?? [0, 0],
            'best' => $best ?? [0, 0],
            'decided' => $homeRange['min'] === $homeRange['max'] && $awayRange['min'] === $awayRange['max'],
        ];
    }

    /**
     * Co już rozliczone, a co czeka (pasek pod napisem NA ŻYWO).
     *
     * @return array<string, mixed>
     */
    private static function progress(Matchday $matchday, bool $final): array
    {
        $questions = MatchdayQuestion::where('matchday_id', $matchday->id)->where('voided', false)->get(['id', 'correct']);
        $events = $matchday->lech_match_id
            ? MatchEvent::where('lech_match_id', $matchday->lech_match_id)->where('type', MatchReport::EVENT_GOAL)->get(['other_player_id'])
            : collect();

        return [
            'squad' => $matchday->lech_match_id !== null && MatchAppearance::where('lech_match_id', $matchday->lech_match_id)->exists(),
            'goals' => $events->count(),
            'assists' => $events->whereNotNull('other_player_id')->count(),
            'questions' => $questions->count(),
            'questions_settled' => $questions->whereNotNull('correct')->count(),
            'final' => $final,
            'conceded' => (int) ($matchday->opponent_goals ?? 0) > 0,
        ];
    }

    /**
     * Teraz (pierwszy wynik końcowy to wynik teraz) i zakres z list wartości dla każdego wyniku końcowego.
     *
     * @param  array<int, int>  $now
     * @param  array<int, int>|null  $mins
     * @param  array<int, int>|null  $maxes
     * @return array{now: int, min: int, max: int}
     */
    private static function range(array $now, ?array $mins = null, ?array $maxes = null): array
    {
        $mins = ($mins ?? $now) ?: [0];
        $maxes = ($maxes ?? $now) ?: [0];

        return ['now' => (int) ($now[0] ?? 0), 'min' => (int) min($mins), 'max' => (int) max($maxes)];
    }

    private static function key(Matchday|int $matchday, string $suffix): string
    {
        return 'live.'.($matchday instanceof Matchday ? $matchday->id : $matchday).'.'.$suffix;
    }
}
