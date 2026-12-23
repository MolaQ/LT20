<?php

namespace App\Support;

use App\Actions\Seasons\BuildListFromPrevious;
use App\Enums\CompetitionType;
use App\Enums\League;
use App\Models\Competition;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tabela rozgrywek ligowych (ligi, podwórkowa, grupy pucharów europejskich) z rozegranych meczów.
 * Kryteria (regulamin, punkt 4): punkty, bilans goli, bramki strzelone, wygrane, remisy,
 * dokładne typy, trafione różnice, trafione rozstrzygnięcia, bonusy (atak + obrona zawodników), czerwone i żółte kartki
 * wystawionych zawodników (mniej = wyżej), punkty Hall of Fame
 * (stan na początku sezonu, HallOfFame::pointsBefore), a na końcu pozycja na liście przedsezonowej.
 * Dokładne typy i bonusy liczymy z kolejek, w których zespół rozegrał mecz w tych rozgrywkach.
 */
final class Standings
{
    /**
     * Puchary europejskie: $entryIds zawęża tabelę do jednej grupy, a $maxRound do meczów fazy grupowej.
     * $live: wyniki kolejki na żywo (LiveScore::tableFixtures), liczone tylko w pamięci, bez dokładnych typów i bonusów.
     *
     * Szybkość (23.12.2026): tabela z rozegranych meczów (same liczby, bez modeli) leży w PageCache, który odświeża się
     * po rozliczeniu kolejki, zmianach listy i nazw, nagrodach HoF i zmianach sezonu. Przy każdym wejściu zostaje
     * tylko dołożenie wyników na żywo, dociągnięcie zespołów i sortowanie. W transakcji (rozliczenie, losowania,
     * koniec sezonu) liczymy zawsze od nowa i nic nie zapisujemy, żeby nie zapamiętać niezatwierdzonych danych.
     *
     * @param  array<int, int>|null  $entryIds
     * @param  list<array{round: int, home_entry_id: int, away_entry_id: int|null, home_goals: int, away_goals: int}>  $live
     * @return Collection<int, array{entry_id: int, team: SeasonTeam, played: int, won: int, drawn: int, lost: int, for: int, against: int, diff: int, points: int, exact: int, diff_hits: int, outcome_hits: int, bonus: int, red: int, yellow: int, hof: int}>
     */
    public static function for(Competition $competition, ?array $entryIds = null, ?int $maxRound = null, array $live = []): Collection
    {
        /** @var Collection<int, SeasonTeam>|null $loaded zespoły, gdy tabela liczyła się w tym żądaniu (bez drugiego zapytania) */
        $loaded = null;
        $compute = function () use ($competition, $entryIds, $maxRound, &$loaded): array {
            [$tally, $loaded] = self::tally($competition, $entryIds, $maxRound);

            return $tally;
        };

        if (DB::transactionLevel() > 0) {
            $tally = $compute();
        } else {
            $ids = $entryIds;
            if ($ids !== null) {
                sort($ids);
            }
            $key = 'standings:'.$competition->id.':'.($ids === null ? 'all' : md5(implode(',', $ids))).':'.($maxRound ?? 'all');
            $tally = PageCache::remember($key, $compute);
        }

        $rows = $tally['rows'];

        foreach ($live as $fixture) {
            if ($maxRound !== null && $fixture['round'] > $maxRound) {
                continue;
            }
            self::addMatch($rows, (int) $fixture['home_entry_id'], (int) $fixture['home_goals'], (int) $fixture['away_goals']);
            if ($fixture['away_entry_id'] !== null) {
                self::addMatch($rows, (int) $fixture['away_entry_id'], (int) $fixture['away_goals'], (int) $fixture['home_goals']);
            }
        }

        $loaded ??= SeasonTeam::with(['user:id,name,team_name', 'bot:id,name'])
            ->whereIn('id', array_values(array_filter($tally['teams'])))
            ->get()
            ->keyBy('id');

        foreach ($rows as $entryId => &$row) {
            $row['team'] = $loaded->get($tally['teams'][$entryId] ?? 0);
            $row['diff'] = $row['for'] - $row['against'];
        }
        unset($row);

        return self::sort($rows);
    }

    /**
     * Tabela z rozegranych meczów bez modeli (do zapamiętania): wiersze po id wpisu i id zespołu każdego wpisu,
     * plus wczytane zespoły (tylko dla bieżącego żądania).
     *
     * @param  array<int, int>|null  $entryIds
     * @return array{0: array{rows: array<int, array<string, int|float>>, teams: array<int, int|null>}, 1: Collection<int, SeasonTeam>}
     */
    private static function tally(Competition $competition, ?array $entryIds, ?int $maxRound): array
    {
        $entries = $competition->entries()
            ->when($entryIds !== null, fn ($q) => $q->whereIn('id', $entryIds))
            ->with(['seasonTeam.user:id,name,team_name', 'seasonTeam.bot:id,name'])
            ->get();

        $season = $competition->season;
        $rows = [];
        /** @var array<int, int|null> $teams */
        $teams = $entries->pluck('season_team_id', 'id')->all();
        foreach ($entries as $entry) {
            $rows[$entry->id] = [
                'entry_id' => $entry->id,
                'played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0,
                'for' => 0, 'against' => 0, 'diff' => 0, 'points' => 0,
                'exact' => 0, 'diff_hits' => 0, 'outcome_hits' => 0, 'bonus' => 0, 'offense_bonus' => 0, 'defense_bonus' => 0, 'red' => 0, 'yellow' => 0,
                'hof' => $season ? HallOfFame::teamPointsBefore($season, $entry->seasonTeam?->user_id, $entry->seasonTeam?->bot_id) : 0,
            ];
        }
        $loaded = $entries->pluck('seasonTeam')->filter()->keyBy('id');

        // Surowe wiersze zamiast modeli (szybkość, 15.10.2026): w Lidze podwórkowej to tysiące meczów i dorobków.
        $fixtures = Fixture::where('competition_id', $competition->id)
            ->whereNotNull('home_goals')
            ->when($maxRound !== null, fn ($q) => $q->where('round', '<=', $maxRound))
            ->toBase()
            ->get(['round', 'home_entry_id', 'away_entry_id', 'home_goals', 'away_goals']);

        if ($fixtures->isEmpty()) {
            return [['rows' => $rows, 'teams' => $teams], $loaded];
        }

        $matchdayIds = Matchday::where('season_id', $competition->season_id)->pluck('id', 'number');
        $teamOfEntry = $entries->pluck('season_team_id', 'id');

        $scores = TeamScore::whereIn('matchday_id', $matchdayIds->values())
            ->whereIn('season_team_id', $teamOfEntry->values())
            ->where('score_set', $competition->type->scoreSet()->value)
            ->toBase()
            ->get(['matchday_id', 'season_team_id', 'exact_hit', 'diff_hit', 'outcome_hit', 'offense_bonus', 'defense_bonus', 'red_cards', 'yellow_cards'])
            ->keyBy(fn ($s) => $s->matchday_id.'-'.$s->season_team_id);

        foreach ($fixtures as $fixture) {
            $home = (int) $fixture->home_goals;
            $away = (int) $fixture->away_goals;
            $sides = [[(int) $fixture->home_entry_id, $home, $away]];

            if ($fixture->away_entry_id !== null) {
                $sides[] = [(int) $fixture->away_entry_id, $away, $home];
            }

            foreach ($sides as [$entryId, $for, $against]) {
                if (! self::addMatch($rows, $entryId, $for, $against)) {
                    continue;
                }

                $score = $scores->get(($matchdayIds[$fixture->round] ?? 0).'-'.$teamOfEntry[$entryId]);
                if ($score) {
                    $row = &$rows[$entryId];
                    $row['exact'] += (int) $score->exact_hit;
                    $row['diff_hits'] += (int) $score->diff_hit;
                    $row['outcome_hits'] += (int) $score->outcome_hit;
                    $row['bonus'] += (int) $score->offense_bonus + (int) $score->defense_bonus;
                    // Osobno bonus ofensywny i defensywny (statystyki na /results, 07.12.2026).
                    $row['offense_bonus'] += (int) $score->offense_bonus;
                    $row['defense_bonus'] += (int) $score->defense_bonus;
                    $row['red'] += (int) $score->red_cards;
                    $row['yellow'] += (int) $score->yellow_cards;
                    unset($row);
                }
            }
        }

        return [['rows' => $rows, 'teams' => $teams], $loaded];
    }

    /**
     * Dopisuje jeden mecz do wiersza wpisu (rozegrane, gole, punkty, wynik). false, gdy wpisu nie ma w tabeli.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private static function addMatch(array &$rows, int $entryId, int $for, int $against): bool
    {
        if (! isset($rows[$entryId])) {
            return false;
        }

        $row = &$rows[$entryId];
        $row['played']++;
        $row['for'] += $for;
        $row['against'] += $against;
        $row['points'] += Scoring::matchPoints($for, $against);
        $row[$for > $against ? 'won' : ($for === $against ? 'drawn' : 'lost')]++;

        return true;
    }

    /**
     * Strefa miejsca w tabeli do pokolorowania na bieżąco: 'up' (awans), 'down' (spadek) albo null (regulamin, punkt 9).
     */
    public static function zone(Competition $competition, int $place, int $count): ?string
    {
        $sizes = self::zoneSizes($competition);

        if ($place <= $sizes['up']) {
            return 'up';
        }

        return $place > $count - $sizes['down'] ? 'down' : null;
    }

    /**
     * Ile miejsc awansuje i spada w lidze:
     *  - ligi 2-10: 4 w górę; ligi 1-9: 4 w dół,
     *  - C klasa: po jednym do każdej otwartej ligi podwórkowej 1.x (najwyżej 4; przy starej podwórkowej 4),
     *  - liga podwórkowa: zwycięzca w górę, w dół tyle, ile otwartych lig jest pod nią (Backyard),
     *  - stara podwórkowa (system szwajcarski): 4 w górę.
     *
     * @return array{up: int, down: int}
     */
    public static function zoneSizes(Competition $competition): array
    {
        $open = self::backyardCount($competition->season_id);

        if ($competition->isBackyard()) {
            return ['up' => Backyard::PROMOTED, 'down' => Backyard::relegations($competition->division, $open)];
        }

        return match ($competition->type) {
            CompetitionType::Swiss => ['up' => Promotion::MOVES, 'down' => 0],
            CompetitionType::League => [
                'up' => (int) $competition->tier > 1 ? Promotion::MOVES : 0,
                'down' => (int) $competition->tier === League::CKlasa->value && $open > 0
                    ? Backyard::relegations(0, $open)
                    : Promotion::MOVES,
            ],
            default => ['up' => 0, 'down' => 0],
        };
    }

    /** @var array<int, int> */
    private static array $backyardCounts = [];

    /** Liczba lig nowej Ligi podwórkowej w sezonie (0 = stara podwórkowa albo jej brak). */
    public static function backyardCount(int $seasonId): int
    {
        return self::$backyardCounts[$seasonId] ??= Competition::where('season_id', $seasonId)
            ->where('type', CompetitionType::League->value)
            ->where('tier', League::Podworkowa->value)
            ->count();
    }

    /** @var array<int, array<int, string>> */
    private static array $seasonMoves = [];

    /**
     * Awanse i spadki po ostatniej kolejce sezonu (regulamin, punkt 9), razem z zamianami z czyszczenia z botów:
     * id miejsca na liście (season_teams) => 'up' albo 'down'. Pusta tablica, dopóki ostatnia kolejka
     * lig nie ma wyników (w trakcie sezonu nie pokazujemy prognozy, tylko stałe strefy z zone()).
     *
     * @return array<int, string>
     */
    public static function seasonMoves(int $seasonId): array
    {
        // Zapamiętane między żądaniami (App\Support\PageCache, odświeżane po rozliczeniu kolejki i zmianach listy).
        return self::$seasonMoves[$seasonId] ??= PageCache::remember('standings:season-moves:'.$seasonId, fn () => self::computeSeasonMoves($seasonId));
    }

    /** @return array<int, string> */
    private static function computeSeasonMoves(int $seasonId): array
    {

        $competitions = Competition::where('season_id', $seasonId)
            ->whereIn('type', [CompetitionType::League->value, CompetitionType::Swiss->value])
            ->get();

        $fixtures = Fixture::whereIn('competition_id', $competitions->pluck('id'));
        $lastRound = (clone $fixtures)->max('round');
        $finished = $lastRound !== null
            && ! (clone $fixtures)->where('round', $lastRound)->whereNull('home_goals')->exists();

        if (! $finished) {
            return [];
        }

        $leagues = self::projectedTree($competitions->all());

        return $leagues === [] ? [] : Promotion::movesTree($leagues);
    }

    /**
     * Drzewo lig sezonu do awansów (Promotion::applyTree) z aktualnych tabel: zespoły w kolejności tabeli,
     * człowiek = gracz, który może grać dalej (Players::eligible), rank = kryteria tabeli do wspólnej tabeli poziomu.
     * Po ostatniej kolejce to wynik końcowy, w trakcie sezonu prognoza (podgląd listy na nowy sezon w panelu).
     *
     * @param  array<int, Competition>  $competitions  ligi 1-10 i podwórkowe sezonu
     * @return array<array-key, array{parent: string|null, up: int, group?: string, teams: array<int, array{id: int, human: bool, rank?: list<int>}>}>
     */
    public static function projectedTree(array $competitions): array
    {
        $eligible = Players::eligible()->pluck('id')->flip();
        $leagues = BuildListFromPrevious::leagueTree($competitions);
        foreach ($competitions as $competition) {
            $teams = [];
            foreach (self::for($competition) as $row) {
                $userId = $row['team']->user_id;
                $teams[] = [
                    'id' => (int) $row['team']->id,
                    'human' => $userId !== null && isset($eligible[$userId]),
                    'rank' => BuildListFromPrevious::rank($row),
                ];
            }
            $key = BuildListFromPrevious::treeKey($competition);
            if (isset($leagues[$key])) {
                $leagues[$key]['teams'] = $teams;
            }
        }

        return $leagues;
    }

    /**
     * Id wpisów od najlepszego (klasyfikacja do losowania kolejnej rundy Ligi podwórkowej).
     *
     * @return array<int, int>
     */
    public static function rankedEntryIds(Competition $competition): array
    {
        return self::for($competition)->pluck('entry_id')->all();
    }

    /**
     * Ranking wierszy tabeli kryteriami ligowymi (np. wirtualna tabela zespołów z tego samego miejsca w grupach).
     *
     * @param  array<int|string, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    public static function rank(array $rows): Collection
    {
        return self::sort($rows);
    }

    private static function sort(array $rows): Collection
    {
        return collect($rows)->sort(function (array $a, array $b) {
            foreach (['points', 'diff', 'for', 'won', 'drawn', 'exact', 'diff_hits', 'outcome_hits', 'bonus', 'red', 'yellow', 'hof'] as $key) {
                if ($a[$key] !== $b[$key]) {
                    // Kartki wystawionych zawodników (R10): mniej = wyżej.
                    return in_array($key, ['red', 'yellow'], true) ? $a[$key] <=> $b[$key] : $b[$key] <=> $a[$key];
                }
            }

            return $a['team']->position <=> $b['team']->position;
        })->values();
    }
}
