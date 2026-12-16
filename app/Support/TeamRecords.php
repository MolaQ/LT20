<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\SeasonStatus;
use App\Models\Bot;
use App\Models\Competition;
use App\Models\Fixture;
use App\Models\HallOfFameAward;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Zakładka „Statystyki” na profilu drużyny (16.12.2026): rekordy meczowe ze wszystkich sezonów i rozgrywek
 * (najwyższe zwycięstwo, najwięcej goli w meczu, najwyższa porażka), postęp sezonu na tle średniej wszystkich graczy
 * i najczęstsi rywale. Liczą się tylko kolejki, w których gracz grał sam (team_scores.user_id, jak w PlayerStats).
 */
final class TeamRecords
{
    /**
     * Rekordy meczowe drużyny. Każdy rekord: wynik, rywal, rozgrywki, sezon i kolejka.
     *
     * @return array{win: ?array<string, mixed>, goals: ?array<string, mixed>, scored: ?array<string, mixed>, defeat: ?array<string, mixed>}
     */
    public static function matches(User $user): array
    {
        return PageCache::remember('team-records:'.$user->id, function () use ($user): array {
            $rows = DB::query()->fromSub(
                self::side($user->id, 'home_entry_id', 'away_entry_id', 'c.id as cid, se.id as sid, f.round as rnd, f.id as fid, f.home_goals as mine, f.away_goals as theirs, re.season_team_id as rival_team')
                    ->unionAll(self::side($user->id, 'away_entry_id', 'home_entry_id', 'c.id as cid, se.id as sid, f.round as rnd, f.id as fid, f.away_goals as mine, f.home_goals as theirs, re.season_team_id as rival_team')),
                'x')
                ->orderBy('sid')->orderBy('rnd')->orderBy('fid')
                ->get();

            $pick = function (callable $value, callable $filter) use ($rows): ?object {
                $best = null;
                foreach ($rows as $row) {
                    if (! $filter($row)) {
                        continue;
                    }
                    if ($best === null || $value($row) > $value($best)) {
                        $best = $row;
                    }
                }

                return $best;
            };

            $records = [
                'win' => $pick(fn ($r) => ((int) $r->mine - (int) $r->theirs) * 100 + (int) $r->mine, fn ($r) => (int) $r->mine > (int) $r->theirs),
                'goals' => $pick(fn ($r) => ((int) $r->mine + (int) $r->theirs) * 100 + (int) $r->mine, fn ($r) => (int) $r->mine + (int) $r->theirs > 0),
                'scored' => $pick(fn ($r) => (int) $r->mine * 100 - (int) $r->theirs, fn ($r) => (int) $r->mine > 0),
                'defeat' => $pick(fn ($r) => ((int) $r->theirs - (int) $r->mine) * 100 + (int) $r->theirs, fn ($r) => (int) $r->theirs > (int) $r->mine),
            ];

            $competitions = Competition::whereIn('id', collect($records)->filter()->pluck('cid'))->get()->keyBy('id');
            $seasons = Season::whereIn('id', collect($records)->filter()->pluck('sid'))->get()->keyBy('id');
            $teams = SeasonTeam::whereIn('id', collect($records)->filter()->pluck('rival_team')->filter())->get()->keyBy('id');

            return array_map(function (?object $row) use ($competitions, $seasons, $teams): ?array {
                if ($row === null) {
                    return null;
                }
                $competition = $competitions->get($row->cid);
                $team = $row->rival_team ? $teams->get($row->rival_team) : null;

                return [
                    'mine' => (int) $row->mine,
                    'theirs' => (int) $row->theirs,
                    'rival' => self::teamName($team),
                    'rival_user' => $team?->user_id ? (int) $team->user_id : null,
                    'rival_bot' => $team?->bot_id !== null,
                    'competition' => $competition ? ($competition->name ?: $competition->type->label()) : '',
                    'trophy' => $competition?->trophyKey(),
                    'season' => $seasons->get($row->sid)->title ?? '',
                    'round' => (int) $row->rnd,
                    'fixture' => (int) $row->fid,
                ];
            }, $records);
        });
    }

    /**
     * Punkty za typ w kolejkach sezonu: moje i średnia wszystkich graczy, którzy typowali.
     *
     * @return list<array{number: int, mine: ?int, bonus: int, average: float}>
     */
    public static function progress(User $user, Season $season): array
    {
        $average = DB::table('team_scores')
            ->join('matchdays', 'matchdays.id', '=', 'team_scores.matchday_id')
            ->where('matchdays.season_id', $season->id)
            ->whereNotNull('team_scores.user_id')
            ->where('team_scores.has_tip', true)
            ->groupBy('matchdays.number')
            ->selectRaw('matchdays.number as number, avg(team_scores.tip_points) as avg_points')
            ->pluck('avg_points', 'number');

        $out = [];
        foreach (PremiumStats::rows($user, $season) as $row) {
            $out[] = [
                'number' => $row['number'],
                'mine' => $row['has_tip'] ? $row['points'] : null,
                'bonus' => $row['bonus'],
                'average' => round((float) ($average[$row['number']] ?? 0), 2),
            ];
        }

        return $out;
    }

    /**
     * Najczęstsi rywale-gracze (wszystkie sezony): bilans bezpośredni, od największej liczby meczów.
     *
     * @return list<array<string, mixed>>
     */
    public static function rivals(User $user, int $limit = 9): array
    {
        $records = PlayerStats::rivalRecords($user->id);
        uasort($records, fn ($a, $b) => ($b['won'] + $b['drawn'] + $b['lost']) <=> ($a['won'] + $a['drawn'] + $a['lost']));
        $records = array_slice($records, 0, $limit, true);

        if ($records === []) {
            return [];
        }

        $users = User::whereIn('id', array_keys($records))->get(['id', 'name', 'team_name'])->keyBy('id');
        $h2h = self::headToHead($user);
        $out = [];
        foreach ($records as $id => $record) {
            $rival = $users->get($id);
            if (! $rival) {
                continue;
            }
            $duels = $h2h[(int) $id] ?? [];
            $out[] = ['name' => $rival->team_name ?: $rival->name, 'url' => route('team.show', $rival), 'user_id' => (int) $id,
                'played' => $record['won'] + $record['drawn'] + $record['lost'],
                'for' => array_sum(array_column($duels, 'mine')), 'against' => array_sum(array_column($duels, 'theirs')),
                'matches' => $duels] + $record;
        }

        return $out;
    }

    /**
     * Rozgrywki sezon po sezonie (16.12.2026): dla każdego typu rozgrywek (liga, Puchar Polski, puchary europejskie,
     * Liga Legend) wszystkie sezony drużyny z wynikiem (miejsce albo etap), bilansem, meczami, trofeum i linkiem do wyników.
     *
     * @return array<string, array{label: string, trophy: string, titles: int, seasons: list<array<string, mixed>>}>
     */
    public static function journey(User $user): array
    {
        $seasons = Season::whereIn('id', SeasonTeam::where('user_id', $user->id)->select('season_id'))->orderByDesc('number')->get();
        $won = HallOfFameAward::where('user_id', $user->id)->whereNotNull('trophy')->whereNotNull('competition_id')->pluck('competition_id')->map(fn ($id) => (int) $id)->all();
        $labels = ['league' => __('League'), 'cup' => CompetitionType::Cup->label(), 'european' => __('European cups'), 'legends' => CompetitionType::Legends->label()];
        $out = [];

        foreach ($seasons as $season) {
            foreach (PlayerStats::competitions($user, $season) as $row) {
                $type = $row['type'];
                $slot = match (true) {
                    in_array($type, [CompetitionType::League, CompetitionType::Swiss], true) => 'league',
                    $type->isEuropean() => 'european',
                    $type === CompetitionType::Cup => 'cup',
                    $type === CompetitionType::Legends => 'legends',
                    default => null,
                };
                if ($slot === null) {
                    continue;
                }
                $lastMatch = $row['matches'] === [] ? null : $row['matches'][array_key_last($row['matches'])];
                $round = $row['eliminated_round'] ?? ($lastMatch['round'] ?? null);
                $params = ['season_slug' => 'sezon-'.$season->number, 'competition_slug' => $row['slug']];
                if ($round) {
                    $params['round_slug'] = 'kolejka-'.$round;
                }
                $played = array_values(array_filter($row['matches'], fn ($m) => $m['played']));
                $winner = in_array($row['competition_id'], $won, true);

                $out[$slot] ??= ['label' => $labels[$slot], 'trophy' => $row['trophy'], 'titles' => 0, 'seasons' => []];
                $out[$slot]['titles'] += $winner ? 1 : 0;
                $out[$slot]['seasons'][] = [
                    'season' => $season->title,
                    'current' => $season->status !== SeasonStatus::Finished,
                    'name' => $row['name'],
                    'trophy' => $row['trophy'],
                    'status' => $winner ? __('Winner') : $row['status'],
                    'winner' => $winner,
                    'out' => (bool) $row['eliminated_round'],
                    'won' => count(array_filter($played, fn ($m) => $m['outcome'] === 'W')),
                    'drawn' => count(array_filter($played, fn ($m) => $m['outcome'] === 'D')),
                    'lost' => count(array_filter($played, fn ($m) => $m['outcome'] === 'L')),
                    'matches' => $played,
                    'url' => route('results', $params).'?team='.$row['team_id'],
                ];
            }
        }

        // Kolejność jak na kaflach rozgrywek: liga, puchar, puchary europejskie, Liga Legend.
        return array_filter(array_merge(array_fill_keys(['league', 'cup', 'european', 'legends'], null), $out));
    }

    /**
     * Pojedynki z rywalami-graczami (wszystkie sezony): rywal => mecze od najnowszego, z wynikiem i rozgrywkami.
     *
     * @return array<int, list<array{mine: int, theirs: int, outcome: string, competition: string, trophy: string, season: string, round: int}>>
     */
    public static function headToHead(User $user): array
    {
        return PageCache::remember('team-h2h2:'.$user->id, function () use ($user): array {
            $rows = DB::query()->fromSub(
                self::duelSide($user->id, 'home_entry_id', 'away_entry_id', 'rs.user_id as rival, c.id as cid, se.id as sid, se.number as sn, f.round as rnd, f.id as fid, f.home_goals as mine, f.away_goals as theirs,
                    CASE WHEN f.winner_entry_id IS NULL THEN 0 WHEN f.winner_entry_id = f.home_entry_id THEN 1 ELSE -1 END as tb')
                    ->unionAll(self::duelSide($user->id, 'away_entry_id', 'home_entry_id', 'rs.user_id as rival, c.id as cid, se.id as sid, se.number as sn, f.round as rnd, f.id as fid, f.away_goals as mine, f.home_goals as theirs,
                    CASE WHEN f.winner_entry_id IS NULL THEN 0 WHEN f.winner_entry_id = f.away_entry_id THEN 1 ELSE -1 END as tb')),
                'x')
                ->orderByDesc('sn')->orderByDesc('rnd')->orderByDesc('fid')
                ->get();

            $competitions = Competition::whereIn('id', $rows->pluck('cid')->unique())->get()->keyBy('id');
            $seasons = Season::whereIn('id', $rows->pluck('sid')->unique())->get()->keyBy('id');
            $out = [];
            foreach ($rows as $row) {
                $mine = (int) $row->mine;
                $theirs = (int) $row->theirs;
                $competition = $competitions->get($row->cid);
                $out[(int) $row->rival][] = [
                    'mine' => $mine,
                    'theirs' => $theirs,
                    'outcome' => $mine === $theirs && (int) $row->tb !== 0 ? ((int) $row->tb > 0 ? 'W' : 'L') : ($mine > $theirs ? 'W' : ($mine === $theirs ? 'D' : 'L')),
                    'competition' => $competition ? ($competition->name ?: $competition->type->label()) : '',
                    'trophy' => $competition?->trophyKey() ?? '',
                    'season' => $seasons->get($row->sid)->title ?? '',
                    'round' => (int) $row->rnd,
                    'fixture' => (int) $row->fid,
                ];
            }

            return $out;
        });
    }

    /**
     * Mecze gracza jedną stroną z rywalem-graczem, który grał swoim miejscem w tej kolejce.
     *
     * @param  literal-string  $select
     */
    private static function duelSide(int $userId, string $mine, string $theirs, string $select): QueryBuilder
    {
        return self::side($userId, $mine, $theirs, $select)
            ->join('team_scores as rs', fn (JoinClause $j) => $j->on('rs.matchday_id', '=', 'fm.id')
                ->on('rs.season_team_id', '=', 're.season_team_id')
                ->on('rs.score_set', '=', DB::raw(GameStars::SCORE_SET_SQL)))
            ->whereNotNull('rs.user_id')
            ->where('rs.user_id', '!=', $userId);
    }

    private static function teamName(?SeasonTeam $team): string
    {
        if ($team === null) {
            return Fixture::virtualOpponent();
        }
        if ($team->user_id) {
            $owner = User::find($team->user_id, ['id', 'name', 'team_name']);

            return $owner ? ($owner->team_name ?: $owner->name) : '';
        }

        return $team->bot_id ? (string) Bot::whereKey($team->bot_id)->value('name') : '';
    }

    /**
     * Mecze gracza jedną stroną (gospodarz albo gość), z rywalem (albo bez, przy wirtualnym rywalu w podwórkowej).
     *
     * @param  literal-string  $select
     */
    private static function side(int $userId, string $mine, string $theirs, string $select): QueryBuilder
    {
        return DB::table('fixtures as f')
            ->join('competitions as c', 'c.id', '=', 'f.competition_id')
            ->join('seasons as se', 'se.id', '=', 'c.season_id')
            ->join('matchdays as fm', fn (JoinClause $j) => $j->on('fm.season_id', '=', 'c.season_id')->on('fm.number', '=', 'f.round'))
            ->join('competition_entries as me', 'me.id', '=', 'f.'.$mine)
            ->leftJoin('competition_entries as re', 're.id', '=', 'f.'.$theirs)
            ->join('team_scores as ms', fn (JoinClause $j) => $j->on('ms.matchday_id', '=', 'fm.id')
                ->on('ms.season_team_id', '=', 'me.season_team_id')
                ->on('ms.score_set', '=', DB::raw(GameStars::SCORE_SET_SQL)))
            ->whereNotNull('f.home_goals')
            ->where('ms.user_id', $userId)
            ->selectRaw($select);
    }
}
