<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\BotTip;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\HallOfFameAward;
use App\Models\LechPlayer;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\Tip;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Statystyki premium (przebudowa 2.0, etap I): forma, punkty w kolejkach, serie i odznaki, „co jeśli” i mapa typów.
 * Obliczenia na tablicach są czyste (testy bez bazy), a metody z bazy tylko zbierają dane.
 *
 * Wiersz kolejki: number, has_tip, points (punkty za typ 0-3), bonus (atak + obrona razem z pytaniami),
 * questions (bonus z pytań), outcome, diff, exact.
 */
final class PremiumStats
{
    /** Największa liczba goli w siatkach „co jeśli” i mapy typów (wyżej = „4+”). */
    public const GRID = 4;

    /**
     * Podsumowanie zakończonego sezonu (2.4.122) wisi na profilu i w „Moje statystyki”, dopóki nowy sezon nie ma
     * tylu rozegranych kolejek. Potem zostaje już tylko karta bieżącego sezonu.
     */
    public const SUMMARY_MATCHDAYS = 5;

    /**
     * Rozliczone kolejki gracza w sezonie (tylko te, które grał sam, nie bot za niego).
     *
     * @return list<array{number: int, has_tip: bool, points: int, bonus: int, questions: int, outcome: bool, diff: bool, exact: bool}>
     */
    public static function rows(User $user, Season $season): array
    {
        $team = SeasonTeam::where('season_id', $season->id)->where('user_id', $user->id)->first();

        if (! $team) {
            return [];
        }

        return array_values(TeamScore::query()
            ->join('matchdays', 'matchdays.id', '=', 'team_scores.matchday_id')
            ->where('team_scores.season_team_id', $team->id)
            ->where('team_scores.user_id', $user->id)
            ->where('matchdays.status', MatchdayStatus::Played->value)
            ->orderBy('matchdays.number')
            ->select('team_scores.*', 'matchdays.number')
            ->get()
            ->unique('matchday_id')
            ->map(fn (TeamScore $s) => [
                'number' => (int) $s->getAttribute('number'),
                'has_tip' => (bool) $s->has_tip,
                'points' => (int) $s->tip_points,
                'bonus' => (int) $s->offense_bonus + (int) $s->defense_bonus,
                'questions' => (int) $s->question_offense + (int) $s->question_defense,
                'outcome' => (bool) $s->outcome_hit,
                'diff' => (bool) $s->diff_hit,
                'exact' => (bool) $s->exact_hit,
            ])
            ->all());
    }

    /**
     * Forma z ostatnich kolejek: procent zdobytych punktów za typ (3 na kolejkę).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function form(array $rows, int $last = 5): int
    {
        $recent = array_slice($rows, -$last);

        return $recent === [] ? 0 : (int) round(array_sum(array_column($recent, 'points')) / (3 * count($recent)) * 100);
    }

    /**
     * Serie trafionych rozstrzygnięć: obecna i najlepsza, oraz liczba dokładnych wyników.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{current: int, best: int, exact: int, outcome: int, played: int}
     */
    public static function streaks(array $rows): array
    {
        $current = $best = 0;
        foreach ($rows as $row) {
            $current = $row['has_tip'] && $row['outcome'] ? $current + 1 : 0;
            $best = max($best, $current);
        }

        return [
            'current' => $current,
            'best' => $best,
            'exact' => count(array_filter($rows, fn ($r) => $r['exact'])),
            'outcome' => count(array_filter($rows, fn ($r) => $r['outcome'])),
            'played' => count($rows),
        ];
    }

    /**
     * Odznaki sezonu: zdobyte i do zdobycia (z podpowiedzią).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{key: string, label: string, hint: string, earned: bool}>
     */
    public static function badges(array $rows): array
    {
        $streaks = self::streaks($rows);
        $tipped = array_filter($rows, fn ($r) => $r['has_tip']);

        $list = [
            ['sniper', __('Sniper'), __('Hit the exact score'), $streaks['exact'] > 0],
            ['streak_3', __('On a roll'), __('3 correct outcomes in a row'), $streaks['best'] >= 3],
            ['streak_5', __('Unstoppable'), __('5 correct outcomes in a row'), $streaks['best'] >= 5],
            ['ever_present', __('Ever present'), __('Tip every matchday (at least 3)'), count($rows) >= 3 && count($tipped) === count($rows)],
            ['quiz', __('Quiz master'), __('Get 3 question bonuses in one matchday'), max([0, ...array_column($rows, 'questions')]) >= 3],
            ['playmaker', __('Playmaker'), __('Get 4 bonus points in one matchday'), max([0, ...array_column($rows, 'bonus')]) >= 4],
            ['double_exact', __('Double strike'), __('Hit the exact score twice'), $streaks['exact'] >= 2],
        ];

        return array_map(fn ($b) => ['key' => $b[0], 'label' => $b[1], 'hint' => $b[2], 'earned' => $b[3]], $list);
    }

    /**
     * „Co jeśli”: punkty za typ gracza (i rywala) dla każdego wyniku meczu 0:0 … 4:4.
     *
     * @param  array{0: int, 1: int}|null  $mine  [Lech, rywal]
     * @param  array{0: int, 1: int}|null  $rival
     * @return array<int, array<int, array{me: ?int, rival: ?int}>>
     */
    public static function whatIf(?array $mine, ?array $rival): array
    {
        $grid = [];
        for ($lech = 0; $lech <= self::GRID; $lech++) {
            for ($opponent = 0; $opponent <= self::GRID; $opponent++) {
                $grid[$lech][$opponent] = [
                    'me' => $mine ? Scoring::tip($mine[0], $mine[1], $lech, $opponent)['points'] : null,
                    'rival' => $rival ? Scoring::tip($rival[0], $rival[1], $lech, $opponent)['points'] : null,
                ];
            }
        }

        return $grid;
    }

    /**
     * Mapa typów: ile razy typowano każdy wynik (gole powyżej GRID liczą się jako GRID, czyli „4+”).
     *
     * @param  iterable<array{0: int, 1: int}>  $tips
     * @return array{grid: array<int, array<int, int>>, max: int, count: int}
     */
    public static function tipMap(iterable $tips): array
    {
        $grid = array_fill(0, self::GRID + 1, array_fill(0, self::GRID + 1, 0));
        $count = 0;
        foreach ($tips as [$lech, $opponent]) {
            $grid[min($lech, self::GRID)][min($opponent, self::GRID)]++;
            $count++;
        }

        return ['grid' => $grid, 'max' => max(1, ...array_map('max', $grid)), 'count' => $count];
    }

    /** Kolejka do „co jeśli” i mapy typów: najbliższa nierozliczona z terminem, a gdy brak, ostatnia rozegrana. */
    public static function focusMatchday(Season $season): ?Matchday
    {
        $matchdays = Matchday::where('season_id', $season->id)->orderBy('number')->get();

        return $matchdays->first(fn (Matchday $m) => $m->status === MatchdayStatus::Planned && $m->kickoff_at !== null)
            ?? $matchdays->where('status', MatchdayStatus::Played)->last();
    }

    /**
     * Rywal w lidze w danej kolejce i jego typ (typ dopiero po pierwszym gwizdku, żeby nie zdradzać go wcześniej).
     *
     * @return array{name: string, tip: array{0: int, 1: int}|null}|null
     */
    public static function rival(User $user, Matchday $matchday): ?array
    {
        $other = LeagueRival::team($user, $matchday);

        if (! $other) {
            return null;
        }

        $tip = null;
        if (! $matchday->isOpenForTips()) {
            $row = $other->user_id
                ? Tip::where('matchday_id', $matchday->id)->where('user_id', $other->user_id)->first(['lech_goals', 'opponent_goals'])
                : BotTip::where('matchday_id', $matchday->id)->where('season_team_id', $other->id)->first(['lech_goals', 'opponent_goals']);
            $tip = $row ? [(int) $row->lech_goals, (int) $row->opponent_goals] : null;
        }

        return ['name' => $other->name, 'tip' => $tip];
    }

    /**
     * Typy graczy w kolejce (bez botów), opcjonalnie tylko z ligi gracza.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function tips(Matchday $matchday, ?User $leagueOf = null): array
    {
        $query = Tip::where('matchday_id', $matchday->id);

        if ($leagueOf) {
            $team = SeasonTeam::where('season_id', $matchday->season_id)->where('user_id', $leagueOf->id)->first();
            $competitionIds = $team ? CompetitionEntry::where('season_team_id', $team->id)
                ->whereHas('competition', fn ($q) => $q->whereIn('type', [CompetitionType::League->value, CompetitionType::Swiss->value]))
                ->pluck('competition_id') : collect();
            $userIds = SeasonTeam::whereIn('id', CompetitionEntry::whereIn('competition_id', $competitionIds)->select('season_team_id'))
                ->whereNotNull('user_id')->pluck('user_id');
            $query->whereIn('user_id', $userIds);
        }

        return array_values($query->get(['lech_goals', 'opponent_goals'])
            ->map(fn (Tip $t) => [(int) $t->lech_goals, (int) $t->opponent_goals])
            ->all());
    }

    /**
     * Twój sezon w liczbach (podsumowanie gracza, 09.12.2026): punkty, najlepsza kolejka, celność, ulubiony typ
     * (z perspektywy Lecha: gole Lecha, gole rywala), miejsce w lidze i najwyższe zwycięstwo we wszystkich rozgrywkach.
     *
     * Od 2.4.122 (podsumowanie sezonu do udostępnienia) także trofea zdobyte w sezonie i wynik w pucharach
     * (Puchar Polski, puchary europejskie, Liga Legend), a przy zakończonym sezonie flaga finished.
     *
     * Od 25.12.2026 („Twój sezon”) także najlepszy typ sezonu (best_tip), ulubiony zawodnik (player) i porównanie
     * z innymi graczami (compare).
     *
     * @return array{played: int, points: int, tip_points: int, bonus: int, best: array{number: int, points: int}|null, exact: int, outcome: int, favourite: array{0: int, 1: int, 2: int}|null, league: array{name: string, place: int, of: int}|null, win: array{rival: string, score: string, competition: string}|null, trophies: list<array{key: string, label: string}>, cups: list<array{name: string, key: string, status: string, won: bool}>, finished: bool, best_tip: array{score: string, fixture: string, number: int, percent: int}|null, player: array{name: string, number: int|null, matchdays: int, wins: int, games: int, points: int}|null, compare: array{average: int, best: int, better_than: int, players: int}|null}|null
     */
    public static function wrap(User $user, Season $season): ?array
    {
        $team = SeasonTeam::where('season_id', $season->id)->where('user_id', $user->id)->first();
        if (! $team) {
            return null;
        }

        $rows = self::rows($user, $season);
        $streaks = self::streaks($rows);
        $best = null;
        foreach ($rows as $row) {
            $total = $row['points'] + $row['bonus'];
            if ($best === null || $total > $best['points']) {
                $best = ['number' => $row['number'], 'points' => $total];
            }
        }

        // Ulubiony typ: najczęstszy wynik w typach sezonu (remis liczby typów: ten, który padł wcześniej).
        $counts = [];
        $tips = Tip::where('user_id', $user->id)->whereIn('matchday_id', Matchday::where('season_id', $season->id)->select('id'))
            ->orderBy('matchday_id')->get(['lech_goals', 'opponent_goals']);
        foreach ($tips as $tip) {
            $key = (int) $tip->lech_goals.':'.(int) $tip->opponent_goals;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        $favourite = null;
        if ($counts !== []) {
            $top = max($counts);
            [$lech, $opponent] = array_map('intval', explode(':', (string) array_search($top, $counts, true)));
            $favourite = [$lech, $opponent, $top];
        }

        $entries = CompetitionEntry::where('season_team_id', $team->id)->with('competition')->get();
        $points = array_sum(array_column($rows, 'points')) + array_sum(array_column($rows, 'bonus'));
        $extras = Modules::enabled(Modules::SEASON_CARDS);

        return [
            'played' => count($rows),
            'points' => $points,
            'tip_points' => array_sum(array_column($rows, 'points')),
            'bonus' => array_sum(array_column($rows, 'bonus')),
            'best' => $best,
            'exact' => $streaks['exact'],
            'outcome' => $rows === [] ? 0 : (int) round($streaks['outcome'] / count($rows) * 100),
            'favourite' => $favourite,
            'league' => self::leaguePlace($entries),
            'win' => self::biggestWin($entries),
            'trophies' => self::seasonTrophies($user, $season),
            'cups' => self::cupRuns($user, $season),
            'finished' => $season->status === SeasonStatus::Finished,
            // Moduł „Twój sezon” wyłączony: karta bez nowych części (null = ukryte).
            'best_tip' => $extras ? self::bestTip($user, $season) : null,
            'player' => $extras ? self::favouritePlayer($user, $season) : null,
            'compare' => $extras ? self::compare($user, $season, $points) : null,
        ];
    }

    /**
     * Najlepszy typ sezonu (25.12.2026): dokładnie trafiony wynik, który trafiło najmniej graczy (procent wszystkich
     * typów na ten mecz). Przy równym procencie późniejsza kolejka. Null, gdy gracz nie trafił żadnego wyniku.
     *
     * @return array{score: string, fixture: string, number: int, percent: int}|null
     */
    private static function bestTip(User $user, Season $season): ?array
    {
        $hits = Tip::query()
            ->join('matchdays', 'matchdays.id', '=', 'tips.matchday_id')
            ->where('tips.user_id', $user->id)
            ->where('matchdays.season_id', $season->id)
            ->where('matchdays.status', MatchdayStatus::Played->value)
            ->whereColumn('tips.lech_goals', 'matchdays.lech_goals')
            ->whereColumn('tips.opponent_goals', 'matchdays.opponent_goals')
            ->pluck('tips.matchday_id');
        if ($hits->isEmpty()) {
            return null;
        }

        $totals = Tip::whereIn('matchday_id', $hits)->selectRaw('matchday_id, count(*) as n')->groupBy('matchday_id')->pluck('n', 'matchday_id');
        $exact = Tip::query()
            ->join('matchdays', 'matchdays.id', '=', 'tips.matchday_id')
            ->whereIn('tips.matchday_id', $hits)
            ->whereColumn('tips.lech_goals', 'matchdays.lech_goals')
            ->whereColumn('tips.opponent_goals', 'matchdays.opponent_goals')
            ->selectRaw('tips.matchday_id, count(*) as n')->groupBy('tips.matchday_id')->pluck('n', 'tips.matchday_id');

        $best = null;
        foreach (Matchday::whereIn('id', $hits)->get() as $matchday) {
            $percent = (int) round((int) ($exact[$matchday->id] ?? 1) * 100 / max(1, (int) ($totals[$matchday->id] ?? 1)));
            if ($best === null || [$percent, -$matchday->number] < [$best['percent'], -$best['number']]) {
                $best = [
                    'score' => $matchday->orderScore($matchday->lech_goals, $matchday->opponent_goals),
                    'fixture' => (string) $matchday->fixture,
                    'number' => (int) $matchday->number,
                    'percent' => max(1, $percent),
                ];
            }
        }

        return $best;
    }

    /**
     * Ulubiony zawodnik sezonu (25.12.2026, od 2.4.176 po wygranych): zawodnik, z którym w składzie drużyna gracza
     * wygrała najwięcej meczów (wszystkie rozgrywki, wynik jak w Gwiazdach gry: GameStars::results). Przy remisie
     * więcej kolejek w składzie, potem więcej punktów dla drużyny (gole, asysty, czyste konta: atak + obrona
     * razy liczba meczów). Liczą się tylko rozliczeni zawodnicy (counted), zablokowani nie.
     *
     * @return array{name: string, number: int|null, matchdays: int, wins: int, games: int, points: int}|null
     */
    private static function favouritePlayer(User $user, Season $season): ?array
    {
        $top = DB::table('designated_players as dp')
            ->join('matchdays as m', 'm.id', '=', 'dp.matchday_id')
            ->leftJoinSub(GameStars::results($season->id), 'r', function (JoinClause $join): void {
                $join->on('r.matchday_id', '=', 'dp.matchday_id')
                    ->on('r.score_set', '=', 'dp.score_set')
                    ->on('r.user_id', '=', 'dp.user_id');
            })
            ->where('dp.user_id', $user->id)
            ->where('m.season_id', $season->id)
            ->where('m.status', MatchdayStatus::Played->value)
            ->where('dp.counted', true)
            ->groupBy('dp.lech_player_id')
            ->selectRaw('dp.lech_player_id as id, COALESCE(SUM(r.won), 0) as wins, COALESCE(SUM(r.games), 0) as games,
                COUNT(DISTINCT dp.matchday_id) as matchdays, SUM((dp.attack + dp.defense) * dp.matches) as points')
            ->orderByDesc('wins')
            ->orderByDesc('matchdays')
            ->orderByDesc('points')
            ->orderBy('dp.lech_player_id')
            ->first();
        $player = $top ? LechPlayer::find((int) $top->id) : null;

        return $player ? [
            'name' => (string) $player->name,
            'number' => $player->number,
            'matchdays' => (int) $top->matchdays,
            'wins' => (int) $top->wins,
            'games' => (int) $top->games,
            'points' => (int) $top->points,
        ] : null;
    }

    /**
     * Na tle innych graczy (25.12.2026): średnia punktów graczy w sezonie (typy i bonusy, jak w rows), najlepszy wynik
     * i procent graczy z mniejszą liczbą punktów niż $mine. W pamięci do kolejnej rozegranej kolejki. Null przy
     * mniej niż dwóch graczach.
     *
     * @return array{average: int, best: int, better_than: int, players: int}|null
     */
    private static function compare(User $user, Season $season, int $mine): ?array
    {
        $played = Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Played->value)->count();
        /** @var array<int, int> $totals */
        $totals = PageCache::remember('season-compare:'.$season->id.':'.$played, function () use ($season): array {
            $sums = [];
            $seen = [];
            TeamScore::query()
                ->join('matchdays', 'matchdays.id', '=', 'team_scores.matchday_id')
                ->where('matchdays.season_id', $season->id)
                ->where('matchdays.status', MatchdayStatus::Played->value)
                ->whereNotNull('team_scores.user_id')
                ->orderBy('team_scores.id')
                ->toBase()
                ->select('team_scores.user_id', 'team_scores.matchday_id', 'team_scores.tip_points', 'team_scores.offense_bonus', 'team_scores.defense_bonus')
                ->get()
                ->each(function (object $row) use (&$sums, &$seen): void {
                    // Jedna kolejka liczy się raz (jak w rows: pierwszy wiersz kolejki).
                    $key = $row->user_id.':'.$row->matchday_id;
                    if (isset($seen[$key])) {
                        return;
                    }
                    $seen[$key] = true;
                    $sums[(int) $row->user_id] = ($sums[(int) $row->user_id] ?? 0) + (int) $row->tip_points + (int) $row->offense_bonus + (int) $row->defense_bonus;
                });

            return $sums;
        });
        if (count($totals) < 2) {
            return null;
        }
        $others = array_diff_key($totals, [$user->id => true]);
        $below = count(array_filter($others, fn (int $points) => $points < $mine));

        return [
            'average' => (int) round(array_sum($totals) / count($totals)),
            'best' => max(max($totals), $mine),
            'better_than' => $others === [] ? 0 : (int) round($below * 100 / count($others)),
            'players' => count($totals),
        ];
    }

    /**
     * Sezon do karty „Podsumowanie sezonu” obok bieżącego: ostatni zakończony, dopóki nowy sezon (aktywny albo
     * zatwierdzony) nie ma SUMMARY_MATCHDAYS rozegranych kolejek. Null, gdy zakończonego nie ma albo to on jest
     * bieżącym sezonem strony (wtedy jego podsumowanie pokazuje zwykła karta).
     */
    public static function summarySeason(?Season $current): ?Season
    {
        $finished = Season::where('status', SeasonStatus::Finished->value)->orderByDesc('number')->first();
        if (! $finished || ($current && $current->id === $finished->id)) {
            return null;
        }
        if ($current && $current->number > $finished->number
            && Matchday::where('season_id', $current->id)->where('status', MatchdayStatus::Played->value)->count() >= self::SUMMARY_MATCHDAYS) {
            return null;
        }

        return $finished;
    }

    /**
     * Trofea gracza zdobyte w sezonie (gablota Hall of Fame), w kolejności z panelu Hall of Fame.
     *
     * @return list<array{key: string, label: string}>
     */
    private static function seasonTrophies(User $user, Season $season): array
    {
        $names = HallOfFame::trophies();

        return array_values(HallOfFameAward::where('season_id', $season->id)->where('user_id', $user->id)->whereNotNull('trophy')
            ->pluck('trophy')
            ->map(fn ($key) => (string) $key)
            ->unique()
            ->sortBy(fn (string $key) => HallOfFame::trophyRank($key))
            ->map(fn (string $key) => ['key' => $key, 'label' => $names[$key] ?? $key])
            ->all());
    }

    /**
     * Wynik w rozgrywkach poza ligą (Puchar Polski, puchary europejskie, Liga Legend): etap odpadnięcia, miejsce
     * w grupie albo tabeli, a przy zdobytym trofeum „Zwycięzca”.
     *
     * @return list<array{name: string, key: string, status: string, won: bool}>
     */
    private static function cupRuns(User $user, Season $season): array
    {
        $won = HallOfFameAward::where('season_id', $season->id)->where('user_id', $user->id)->whereNotNull('trophy')
            ->whereNotNull('competition_id')->pluck('trophy', 'competition_id');
        $out = [];
        foreach (PlayerStats::competitions($user, $season) as $row) {
            if (in_array($row['type'], [CompetitionType::League, CompetitionType::Swiss], true)) {
                continue;
            }
            $winner = ($won[$row['competition_id']] ?? null) === $row['trophy'];
            $out[] = [
                'name' => $row['name'],
                'key' => $row['trophy'],
                'status' => $winner ? __('Winner') : ($row['status'] !== '' ? $row['status'] : '—'),
                'won' => $winner,
            ];
        }

        return $out;
    }

    /**
     * Miejsce w lidze sezonu (liga albo system szwajcarski).
     *
     * @param  Collection<int, CompetitionEntry>  $entries
     * @return array{name: string, place: int, of: int}|null
     */
    private static function leaguePlace($entries): ?array
    {
        $entry = $entries->first(fn (CompetitionEntry $e) => $e->competition instanceof Competition
            && in_array($e->competition->type, [CompetitionType::League, CompetitionType::Swiss], true));
        if (! $entry || ! $entry->competition instanceof Competition) {
            return null;
        }
        $table = Standings::for($entry->competition)->values();
        $index = $table->search(fn (array $row) => $row['entry_id'] === $entry->id);

        return $index === false ? null : ['name' => (string) ($entry->competition->name ?: $entry->competition->type->label()), 'place' => (int) $index + 1, 'of' => $table->count()];
    }

    /**
     * Najwyższe zwycięstwo sezonu we wszystkich rozgrywkach (różnica bramek, potem więcej strzelonych).
     *
     * @param  Collection<int, CompetitionEntry>  $entries
     * @return array{rival: string, score: string, competition: string}|null
     */
    private static function biggestWin($entries): ?array
    {
        $ids = array_map('intval', $entries->modelKeys());
        if ($ids === []) {
            return null;
        }
        $best = null;
        $bestKey = null;
        $fixtures = Fixture::where(fn ($q) => $q->whereIn('home_entry_id', $ids)->orWhereIn('away_entry_id', $ids))
            ->whereNotNull('home_goals')->whereNotNull('away_goals')
            ->with(['competition', 'home.seasonTeam', 'away.seasonTeam'])->get();
        foreach ($fixtures as $fixture) {
            $home = in_array((int) $fixture->home_entry_id, $ids, true);
            [$for, $against] = $home ? [(int) $fixture->home_goals, (int) $fixture->away_goals] : [(int) $fixture->away_goals, (int) $fixture->home_goals];
            if ($for <= $against) {
                continue;
            }
            $key = [$for - $against, $for];
            if ($bestKey === null || $key > $bestKey) {
                $bestKey = $key;
                $rival = $home ? $fixture->away : $fixture->home;
                $best = [
                    'rival' => $rival instanceof CompetitionEntry && $rival->seasonTeam instanceof SeasonTeam ? (string) $rival->seasonTeam->name : '',
                    'score' => $for.':'.$against,
                    'competition' => $fixture->competition instanceof Competition ? (string) ($fixture->competition->name ?: $fixture->competition->type->label()) : '',
                ];
            }
        }

        return $best;
    }
}
