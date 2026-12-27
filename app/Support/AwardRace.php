<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\League;
use App\Enums\MatchdayStatus;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\DesignatedPlayer;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Wyścig o nagrody indywidualne na żywo (strona /nagrody i zakładka „Nagrody” na profilu drużyny).
 * Liczy to samo co AwardHallOfFame::individual po sezonie, ale z rozliczonych kolejek bieżącego sezonu:
 *  - MVP: trafione rozstrzygnięcia + punkty ataku i obrony zawodników w meczach ligowych,
 *  - Złota Piłka: gole (ofensywa) ze wszystkich rozgrywek,
 *  - Złoty But: punkty ataku zawodników ze wszystkich rozgrywek,
 *  - Złote Rękawice: punkty obrony zawodników w meczach ligowych,
 *  - Boiskowi Chuligani (2.12.2026): punkty za kartki wystawionych zawodników ze wszystkich rozgrywek (cardPoints),
 *  - Ambasador (11.12.2026): najwięcej zaproszonych graczy (link zapraszający, users.referred_by) z potwierdzonym
 *    e-mailem, którzy w tym sezonie pierwszy raz dołączyli do gry (invites()),
 *  - trofeum bieżącej pory roku (25.12.2026): najwięcej punktów z typów w porze roku (YearSeasons, yearSeason()),
 *  - Fair Play (11.12.2026): najmniej punktów za kartki na 1000 minut gry wystawionych zawodników (zawodnik, który nie
 *    gra, nie zmienia wyniku); w klasyfikacji drużyny z co najmniej HallOfFame::FAIR_PLAY_SHARE minut najbardziej
 *    zapracowanej drużyny; pozostałe na końcu tabeli z rank null („poza klasyfikacją”).
 * Liczą się kolejki obecnego właściciela miejsca (nie bota, za którego wskoczył gracz). Remis w trakcie sezonu:
 * wyższa liga, potem wyższa pozycja na liście (kryterium trofeów rozstrzyga dopiero po sezonie).
 * Zmiana miejsca = porównanie z klasyfikacją bez ostatniej rozliczonej kolejki.
 * Królowie strzelców: najwięcej bramek w tabeli ligi, przy remisie wyższe miejsce (jak po sezonie).
 * Wyniki w PageCache (czyszczonym po rozliczeniu kolejki).
 */
final class AwardRace
{
    /** Nagroda => kolumna kryterium. */
    public const AWARDS = [
        'mvp' => 'mvp',
        'golden_ball' => 'goals',
        'golden_boot' => 'boot',
        'golden_gloves' => 'gloves',
        'hooligans' => 'cards',
        'fair_play' => 'fair',
        'ambassador' => 'invites',
    ];

    /** Punkty za kartki zawodnika w meczu (Boiskowi chuligani i Fair Play, 11.12.2026): żółta 1, dwie żółte 3, czerwona 7. */
    public const YELLOW_POINTS = 1;

    public const SECOND_YELLOW_POINTS = 3;

    public const RED_POINTS = 7;

    /** Punkty za kartki jednego zawodnika w meczu ($yellow 0-2, $red bezpośrednia czerwona). */
    public static function cardPoints(int $yellow, bool $red): int
    {
        return match (true) {
            $yellow >= 2 => self::SECOND_YELLOW_POINTS,
            $yellow === 1 => self::YELLOW_POINTS,
            default => 0,
        } + ($red ? self::RED_POINTS : 0);
    }

    /** Wartość nagrody do wyświetlenia: Fair Play z dwoma miejscami po przecinku, reszta liczbą całkowitą. */
    public static function show(string $award, mixed $value): string
    {
        return match ($award) {
            'fair_play' => number_format((float) $value, 2, ',', ''),
            Oracle::KEY => number_format((float) $value, 2, ',', ''),
            default => (string) (int) $value,
        };
    }

    /**
     * Czy drużyna mieści się w klasyfikacji Fair Play: co najmniej HallOfFame::FAIR_PLAY_SHARE minut drużyny, która
     * w sezonie zagrała najwięcej (drużyna ze wszystkich rozgrywek zawsze jest w klasyfikacji).
     */
    public static function fairEligible(int $minutes, int $maxMinutes): bool
    {
        return $minutes > 0 && $minutes >= HallOfFame::FAIR_PLAY_SHARE * $maxMinutes;
    }

    /** Wynik Fair Play: punkty za kartki na 1000 minut gry wystawionych zawodników. */
    public static function fairValue(int $cards, int $minutes): float
    {
        return $minutes > 0 ? round($cards * 1000 / $minutes, 2) : 0.0;
    }

    /**
     * Minuty gry wystawionych zawodników (Fair Play) obecnych właścicieli miejsc: id zespołu => [wszystkie, bez kolejki
     * $skipMatchday]. Liczą się wybory rozliczone (counted, bez przepadłych), czas gry w połowach × 45, osobno dla każdego
     * meczu drużyny w tym typie rozgrywek (Liga Legend: dwa mecze, tak jak kartki).
     *
     * @param  array<int, array{user_id: int|null, bot_id: int|null}>  $owners  id zespołu => właściciel miejsca
     * @return array<int, array{0: int, 1: int}>
     */
    public static function minutes(int $seasonId, array $owners, int $skipMatchday = 0): array
    {
        if ($owners === []) {
            return [];
        }
        $halves = DesignatedPlayer::query()
            ->join('matchdays', 'matchdays.id', '=', 'designated_players.matchday_id')
            ->where('matchdays.season_id', $seasonId)
            ->where('designated_players.counted', true)
            ->groupBy('designated_players.matchday_id', 'designated_players.user_id', 'designated_players.bot_id', 'designated_players.score_set')
            ->selectRaw('designated_players.matchday_id as md, designated_players.user_id as u, designated_players.bot_id as b, designated_players.score_set as s, sum(designated_players.play_time) as halves')
            ->toBase()->get()
            ->mapWithKeys(fn ($r) => [$r->md.'|'.($r->u ? 'u'.$r->u : 'b'.$r->b).'|'.$r->s => (float) $r->halves])->all();

        $scores = TeamScore::query()
            ->join('matchdays', 'matchdays.id', '=', 'team_scores.matchday_id')
            ->where('matchdays.season_id', $seasonId)
            ->whereIn('team_scores.season_team_id', array_keys($owners))
            ->toBase()
            ->get(['team_scores.matchday_id', 'team_scores.season_team_id', 'team_scores.user_id', 'team_scores.bot_id', 'team_scores.score_set']);

        $out = [];
        foreach ($scores as $score) {
            $teamId = (int) $score->season_team_id;
            $owner = $owners[$teamId] ?? null;
            if (! $owner || (int) $score->user_id !== (int) $owner['user_id'] || (int) $score->bot_id !== (int) $owner['bot_id']) {
                continue;
            }
            $key = $score->matchday_id.'|'.($score->user_id ? 'u'.$score->user_id : 'b'.$score->bot_id).'|'.$score->score_set;
            $minutes = (int) round(($halves[$key] ?? 0) * 45);
            $out[$teamId] ??= [0, 0];
            $out[$teamId][0] += $minutes;
            if ((int) $score->matchday_id !== $skipMatchday) {
                $out[$teamId][1] += $minutes;
            }
        }

        return $out;
    }

    /**
     * Ambasador: zaproszeni gracze (users.referred_by) z potwierdzonym e-mailem, którzy w tym sezonie pierwszy raz mają
     * zespół (bez zespołu w żadnym wcześniejszym sezonie): zapraszający => liczba, teraz i przed ostatnią kolejką
     * (dołączenie przed jej gwizdkiem; do strzałek zmiany miejsca).
     *
     * @return array{0: array<int, int>, 1: array<int, int>}
     */
    public static function invites(Season $season, int $lastId = 0): array
    {
        $earlier = Season::where('number', '<', $season->number)->pluck('id')->all();
        $query = DB::table('users')
            ->join('season_teams', 'season_teams.user_id', '=', 'users.id')
            ->where('season_teams.season_id', $season->id)
            ->whereNotNull('users.referred_by')
            ->whereNotNull('users.email_verified_at');
        if ($earlier !== []) {
            $query->whereNotExists(fn ($q) => $q->from('season_teams as earlier')->whereColumn('earlier.user_id', 'users.id')->whereIn('earlier.season_id', $earlier));
        }
        $kickoff = $lastId > 0 ? Matchday::whereKey($lastId)->value('kickoff_at') : null;
        $before = $kickoff ? Carbon::parse($kickoff) : null;

        $now = [];
        $prev = [];
        foreach ($query->get(['users.referred_by', 'season_teams.joined_at']) as $invite) {
            $inviter = (int) $invite->referred_by;
            $now[$inviter] = ($now[$inviter] ?? 0) + 1;
            if ($before && $invite->joined_at && Carbon::parse($invite->joined_at)->lt($before)) {
                $prev[$inviter] = ($prev[$inviter] ?? 0) + 1;
            }
        }

        return [$now, $prev];
    }

    /** @var array<string, mixed> */
    private static array $memo = [];

    /**
     * Opis nagród do widoków: nazwa, ikona, gradient, krótkie kryterium, zasada i jednostka.
     *
     * @return array<string, array{label: string, icon: string, grad: string, short: string, rule: string, unit: string}>
     */
    public static function meta(): array
    {
        return [
            'mvp' => ['label' => __('Season MVP'), 'icon' => 'star', 'grad' => 'from-indigo-500 to-violet-600',
                'short' => __('Outcomes + attack + defence'),
                'rule' => __('Correct outcomes plus your players\' attack and defence points in all competitions.'), 'unit' => __('Pts')],
            'golden_ball' => ['label' => __('Golden Ball'), 'icon' => 'sparkles', 'grad' => 'from-amber-400 to-yellow-600',
                'short' => __('Goals in all competitions'),
                'rule' => __('The most goals in all competitions (points for the tip plus your players\' attack points, without the rival\'s own goals).'), 'unit' => __('Goals')],
            'golden_boot' => ['label' => __('Golden Boot'), 'icon' => 'fire', 'grad' => 'from-orange-500 to-red-600',
                'short' => __('Players\' attack points'),
                'rule' => __('The most attack points of your players (goals and assists) in all competitions.'), 'unit' => __('Pts')],
            'golden_gloves' => ['label' => __('Golden Gloves'), 'icon' => 'shield-check', 'grad' => 'from-teal-500 to-emerald-600',
                'short' => __('Players\' defence and defence questions'),
                'rule' => __('The most defensive bonus points in all competitions: your players\' defence (clean sheets) plus correct defence questions.'), 'unit' => __('Pts')],
            'hooligans' => ['label' => __('Pitch hooligans'), 'icon' => 'hand-raised', 'grad' => 'from-rose-500 to-red-700',
                'short' => __('Cards of your players'),
                'rule' => __('The most cards of your players in all competitions: a yellow card is :yellow point, two yellow cards :second points, a red card :red points.', ['yellow' => self::YELLOW_POINTS, 'second' => self::SECOND_YELLOW_POINTS, 'red' => self::RED_POINTS]), 'unit' => __('Pts')],
            'fair_play' => ['label' => __('Fair Play'), 'icon' => 'hand-thumb-up', 'grad' => 'from-emerald-500 to-green-700',
                'short' => __('Card points per 1000 minutes played (fewer is better)'),
                'rule' => __('The fewest card points per 1000 minutes played by the designated players, so a player who does not play changes nothing. Cards: a yellow card is :yellow point, two yellow cards :second points, a red card :red points. Ranked are teams that played at least :share% of the minutes of the busiest team.', ['yellow' => self::YELLOW_POINTS, 'second' => self::SECOND_YELLOW_POINTS, 'red' => self::RED_POINTS, 'share' => (int) round(HallOfFame::FAIR_PLAY_SHARE * 100)]),
                'unit' => __('Pts/1000 min')],
            'ambassador' => ['label' => __('Ambassador'), 'icon' => 'user-plus', 'grad' => 'from-cyan-500 to-blue-700',
                'short' => __('Invited players who joined the game'),
                'rule' => __('The most invited players (your invitation link) who confirmed their e-mail and joined the game for the first time this season.'), 'unit' => __('Players')],
            // Wyrocznia (16.12.2026): skuteczność odpowiedzi na pytania kolejek (Oracle), z progiem liczby odpowiedzi.
            Oracle::KEY => ['label' => __('Oracle'), 'icon' => 'light-bulb', 'grad' => 'from-sky-600 to-indigo-800',
                'short' => __('Correct answers to the matchday questions'),
                'rule' => __('The highest share of correct answers to the matchday questions. Ranked are players with at least :share% of the answers of the most active player, and at least :min answers. On a tie more correct answers win.', ['share' => (int) round(Oracle::SHARE * 100), 'min' => Oracle::MIN_ANSWERS]),
                'unit' => '%'],
            // Trofeum bieżącej pory roku (25.12.2026): punkty z samych typów w porze roku (YearSeasons).
            YearSeasons::current()['trophy'] => YearSeasons::raceMeta(),
        ];
    }

    /** Sezon wyścigu: bieżący, a bez niego ostatni. */
    public static function season(): ?Season
    {
        return Season::current() ?? Season::orderByDesc('number')->first();
    }

    /**
     * Zespoły sezonu z dorobkiem (teraz i bez ostatniej kolejki), numer ostatniej rozliczonej kolejki i liczba kolejek do końca.
     *
     * @return array{last: int|null, remaining: int, rows: array<int, array<string, mixed>>}
     */
    public static function data(Season $season): array
    {
        return self::$memo['data:'.$season->id] ??= PageCache::remember('awards:v5:'.$season->id, fn () => self::build($season));
    }

    /**
     * Klasyfikacja jednej nagrody: wiersze z miejscem (rank), wartością (value) i zmianą miejsca (move, null bez porównania).
     *
     * @return list<array<string, mixed>>
     */
    public static function ranking(Season $season, string $award): array
    {
        return self::$memo['ranking:'.$season->id.':'.$award] ??= match ($award) {
            self::FRIENDLIES => self::friendlies($season),
            Oracle::KEY => self::oracle($season),
            YearSeasons::current()['trophy'] => self::yearSeason($season),
            default => self::rank(self::data($season), $award),
        };
    }

    /** Król Sparingów na stronie nagród (12.12.2026): klucz obok AWARDS, tabela z Friendlies::ranking. */
    public const FRIENDLIES = 'friendlies';

    /**
     * Klucze wyścigu na stronie nagród: nagrody z AWARDS i Król Sparingów (gdy sparingi są włączone).
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        // Ambasador na końcu (17.12.2026): najpierw nagrody za grę.
        $awards = array_diff(array_keys(self::AWARDS), ['ambassador']);

        // Trofeum bieżącej pory roku (25.12.2026) po Wyroczni.
        return [...$awards, Oracle::KEY, YearSeasons::current()['trophy'], ...(Friendlies::on() ? [self::FRIENDLIES] : []), 'ambassador'];
    }

    /**
     * Wyrocznia (16.12.2026): gracze z rozstrzygniętymi odpowiedziami, najpierw sklasyfikowani (skuteczność, trafienia,
     * liga, pozycja), potem ci z za małą liczbą odpowiedzi (rank null). Zmiana miejsca względem stanu bez ostatniej kolejki.
     *
     * @return list<array<string, mixed>>
     */
    private static function oracle(Season $season): array
    {
        $data = self::data($season);
        $teams = [];
        foreach ($data['rows'] as $row) {
            if ($row['user_id'] !== null) {
                $teams[(int) $row['user_id']] = $row;
            }
        }
        $order = function (array $stats, int $need) use ($teams): array {
            $rows = [];
            foreach ($stats as $userId => $s) {
                if (isset($teams[$userId]) && $s['answered'] >= $need) {
                    $rows[] = ['acc' => Oracle::accuracy($s['hits'], $s['answered']), 'hits' => $s['hits'], 'answered' => $s['answered']] + $teams[$userId];
                }
            }
            usort($rows, fn (array $a, array $b) => [$b['acc'], $b['hits'], $a['tier'], $a['position']] <=> [$a['acc'], $a['hits'], $b['tier'], $b['position']]);

            return $rows;
        };

        $now = Oracle::stats($season->id);
        $need = Oracle::need($now);
        $previous = [];
        if ($data['last']) {
            $before = Oracle::stats($season->id, (int) $data['last']);
            foreach ($order($before, Oracle::need($before)) as $i => $row) {
                $previous[$row['team_id']] = $i + 1;
            }
        }

        $out = [];
        foreach ($order($now, $need) as $i => $row) {
            $rank = $i + 1;
            $out[] = ['rank' => $rank, 'value' => $row['acc'], 'move' => isset($previous[$row['team_id']]) ? $previous[$row['team_id']] - $rank : null, 'need' => $need] + $row;
        }
        $outside = [];
        foreach ($now as $userId => $s) {
            if (isset($teams[$userId]) && $s['answered'] < $need && $s['answered'] > 0) {
                $outside[] = ['rank' => null, 'value' => Oracle::accuracy($s['hits'], $s['answered']), 'move' => null, 'need' => $need,
                    'hits' => $s['hits'], 'answered' => $s['answered']] + $teams[$userId];
            }
        }
        usort($outside, fn (array $a, array $b) => [$b['answered'], $a['tier'], $a['position']] <=> [$a['answered'], $b['tier'], $b['position']]);

        return [...$out, ...$outside];
    }

    /**
     * Trofeum bieżącej pory roku (25.12.2026): klasyfikacja YearSeasons::ranking (tylko gracze, punkty z typów, remis:
     * dokładne wyniki, potem różnice) w kształcie wierszy wyścigu. Pora roku może zacząć się w poprzednim sezonie gry,
     * więc w tabeli są gracze z zespołem w tym sezonie, z miejscem z pełnej klasyfikacji. Bez zmiany miejsca (move null).
     *
     * @return list<array<string, mixed>>
     */
    private static function yearSeason(Season $season): array
    {
        $period = YearSeasons::current();
        $ranking = PageCache::remember('year-season:'.$period['trophy'].':'.$period['year'], fn () => YearSeasons::ranking($period));

        $teams = [];
        foreach (self::data($season)['rows'] as $row) {
            if ($row['user_id'] !== null) {
                $teams[(int) $row['user_id']] = $row;
            }
        }

        $out = [];
        foreach ($ranking as $row) {
            if (isset($teams[$row['user_id']])) {
                $out[] = ['rank' => $row['rank'], 'value' => $row['points'], 'move' => null,
                    'exact_hits' => $row['exact'], 'diff_hits' => $row['diff'], 'outcome_hits' => $row['outcome'], 'tips' => $row['tips']] + $teams[$row['user_id']];
            }
        }

        return $out;
    }

    /**
     * Tabela sparingów sezonu w kształcie wierszy wyścigu (zespół sezonu, herb, liga), wartość = punkty sparingów,
     * do tego mecze, zwycięstwa, remisy, porażki i bramki. Bez zmiany miejsca (move null).
     *
     * @return list<array<string, mixed>>
     */
    private static function friendlies(Season $season): array
    {
        $teams = [];
        foreach (self::data($season)['rows'] as $row) {
            if ($row['user_id'] !== null) {
                $teams[(int) $row['user_id']] = $row;
            }
        }

        $out = [];
        foreach (Friendlies::ranking($season->id, null) as $row) {
            $team = $teams[$row['user']->id] ?? null;
            if ($team === null) {
                continue;
            }
            $out[] = ['rank' => count($out) + 1, 'value' => $row['points'], 'move' => null, 'won' => $row['won'], 'drawn' => $row['drawn'],
                'lost' => $row['lost'], 'for' => $row['for'], 'against' => $row['against'], 'diff' => $row['for'] - $row['against'],
                'played' => $row['played']] + $team;
        }

        return $out;
    }

    /**
     * Wycinek klasyfikacji wokół zespołu: miejsce zespołu i sąsiedzi (albo podium, gdy zespół jest wysoko).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function around(array $rows, int $teamId, int $radius = 2): array
    {
        $index = array_search($teamId, array_column($rows, 'team_id'), true);
        if ($index === false) {
            return [];
        }

        $start = max(0, min($index - $radius, count($rows) - (2 * $radius + 1)));
        $start = $index <= $radius + 1 ? 0 : $start; // blisko podium: od pierwszego miejsca

        return array_slice($rows, $start, 2 * $radius + 1);
    }

    /**
     * Ligi sezonu do klasyfikacji strzelców: id rozgrywek => [nazwa, poziom].
     *
     * @return array<int, array{name: string, tier: int}>
     */
    public static function leagues(Season $season): array
    {
        return self::$memo['leagues:'.$season->id] ??= Competition::where('season_id', $season->id)
            ->whereIn('type', [CompetitionType::League->value, CompetitionType::Swiss->value])
            ->get()
            ->sortBy(fn (Competition $c) => [(int) $c->leagueTier(), (int) $c->division])
            ->mapWithKeys(fn (Competition $c) => [$c->id => [
                'name' => $c->name ?: (League::tryFrom((int) $c->leagueTier())?->label() ?? $c->type->label()),
                'tier' => (int) $c->leagueTier(),
            ]])
            ->all();
    }

    /** Liga (id rozgrywek ligowych), w której gra zespół w sezonie, albo null. */
    public static function leagueOf(Season $season, int $teamId): ?int
    {
        $id = CompetitionEntry::where('season_team_id', $teamId)->whereIn('competition_id', array_keys(self::leagues($season)))->value('competition_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Klasyfikacja strzelców ligi: bramki z tabeli, przy remisie wyższe miejsce.
     *
     * @return list<array<string, mixed>>
     */
    public static function scorers(Competition $competition): array
    {
        return self::$memo['scorers:'.$competition->id] ??= PageCache::remember('awards:scorers:'.$competition->id, function () use ($competition): array {
            $rows = [];
            foreach (Standings::for($competition)->values() as $index => $row) {
                $team = $row['team'];
                if (! $team->user_id && ! $team->bot_id) {
                    continue;
                }
                $rows[] = [
                    'team_id' => $team->id,
                    'user_id' => $team->user_id,
                    'bot' => $team->bot_id !== null && $team->user_id === null,
                    'name' => $team->name,
                    'url' => $team->profileUrl(),
                    'tier' => (int) $competition->leagueTier(),
                    'value' => (int) $row['for'],
                    'played' => (int) $row['played'],
                    'place' => $index + 1,
                ];
            }

            usort($rows, fn ($a, $b) => [$b['value'], $a['place']] <=> [$a['value'], $b['place']]);

            return array_map(fn ($row, $i) => ['rank' => $i + 1, 'move' => null] + $row, $rows, array_keys($rows));
        });
    }

    /** @return array{last: int|null, remaining: int, rows: array<int, array<string, mixed>>} */
    private static function build(Season $season): array
    {
        $teams = SeasonTeam::where('season_id', $season->id)
            ->where(fn ($q) => $q->whereNotNull('user_id')->orWhereNotNull('bot_id'))
            ->with(['user:id,name,team_name', 'bot:id,name'])
            ->get()
            ->keyBy('id');

        $remaining = Matchday::where('season_id', $season->id)->where('status', '!=', MatchdayStatus::Played->value)->count();

        // Ostatnia rozliczona kolejka (z dorobkiem).
        $last = TeamScore::query()
            ->join('matchdays', 'matchdays.id', '=', 'team_scores.matchday_id')
            ->where('matchdays.season_id', $season->id)
            ->orderByDesc('matchdays.number')
            ->first(['matchdays.id as last_id', 'matchdays.number as last_number']);
        $lastId = $last ? (int) $last->getAttribute('last_id') : 0;

        $rows = [];
        foreach ($teams as $team) {
            $rows[$team->id] = [
                'team_id' => $team->id,
                'user_id' => $team->user_id,
                'bot' => $team->user_id === null,
                'name' => $team->name,
                'url' => $team->profileUrl(),
                'tier' => League::forPosition($team->position)->value,
                'position' => $team->position,
                'outcomes' => 0, 'attack' => 0, 'defense' => 0, 'mvp' => 0, 'tip' => 0, 'players_att' => 0, 'q_att' => 0, 'players_def' => 0, 'q_def' => 0, 'goals' => 0, 'boot' => 0, 'gloves' => 0, 'cards' => 0,
                'yellow' => 0, 'red' => 0, 'singles' => 0, 'doubles' => 0, 'matches' => 0, 'minutes' => 0, 'fair' => 0.0, 'eligible' => false, 'invites' => 0,
                'prev' => ['mvp' => 0, 'goals' => 0, 'boot' => 0, 'gloves' => 0, 'cards' => 0, 'matches' => 0, 'minutes' => 0, 'fair' => 0.0, 'eligible' => false, 'invites' => 0],
            ];
        }

        if ($rows !== [] && $lastId > 0) {
            // 17.12.2026: każda nagroda ze wszystkich rozgrywek (osobno tylko królowie strzelców lig).
            // Rozstrzygnięcie raz na kolejkę: typ jest jeden, choć gra w kilku rozgrywkach.
            // Sumy z kolejek sezonu; „p_” = bez ostatniej kolejki (do strzałek zmiany miejsca).
            $sums = TeamScore::query()
                ->join('matchdays', 'matchdays.id', '=', 'team_scores.matchday_id')
                ->where('matchdays.season_id', $season->id)
                ->whereIn('team_scores.season_team_id', array_keys($rows))
                ->groupBy('team_scores.season_team_id', 'team_scores.user_id', 'team_scores.bot_id')
                ->selectRaw('team_scores.season_team_id as team_id, team_scores.user_id as owner_user, team_scores.bot_id as owner_bot,
                    sum(team_scores.offense) as goals,
                    sum(team_scores.offense_bonus) as boot,
                    sum(team_scores.defense_bonus) as gloves,
                    sum(team_scores.tip_points) as tip,
                    sum(team_scores.question_offense) as q_att,
                    sum(team_scores.question_defense) as q_def,
                    sum(team_scores.offense_bonus) as attack,
                    sum(team_scores.defense_bonus) as defense,
                    count(distinct case when team_scores.outcome_hit then team_scores.matchday_id end) as outcomes,
                    sum(case when team_scores.matchday_id <> ? then team_scores.offense else 0 end) as p_goals,
                    sum(case when team_scores.matchday_id <> ? then team_scores.offense_bonus else 0 end) as p_boot,
                    sum(case when team_scores.matchday_id <> ? then team_scores.defense_bonus else 0 end) as p_gloves,
                    sum(case when team_scores.matchday_id <> ? then team_scores.offense_bonus else 0 end) as p_attack,
                    sum(case when team_scores.matchday_id <> ? then team_scores.defense_bonus else 0 end) as p_defense,
                    count(distinct case when team_scores.matchday_id <> ? and team_scores.outcome_hit then team_scores.matchday_id end) as p_outcomes,
                    sum(team_scores.yellow_cards) as yellow,
                    sum(team_scores.red_cards) as red,
                    sum(team_scores.card_points) as cards,
                    sum(case when team_scores.matchday_id <> ? then team_scores.card_points else 0 end) as p_cards,
                    count(*) as matches,
                    sum(case when team_scores.matchday_id <> ? then 1 else 0 end) as p_matches',
                    [$lastId, $lastId, $lastId, $lastId, $lastId, $lastId, $lastId, $lastId])
                ->toBase()
                ->get();

            foreach ($sums as $sum) {
                $team = $teams->get((int) $sum->team_id);
                // Tylko kolejki obecnego właściciela miejsca.
                if (! $team || (int) $sum->owner_user !== (int) $team->user_id || (int) $sum->owner_bot !== (int) $team->bot_id) {
                    continue;
                }
                $row = &$rows[$team->id];
                $row['outcomes'] = (int) $sum->outcomes;
                $row['attack'] = (int) $sum->attack;
                $row['defense'] = (int) $sum->defense;
                $row['mvp'] = $row['outcomes'] + $row['attack'] + $row['defense'];
                $row['goals'] = (int) $sum->goals;
                $row['boot'] = (int) $sum->boot;
                // Złote Rękawice (17.12.2026): jak Złoty But, ze wszystkich rozgrywek.
                $row['gloves'] = (int) $sum->gloves;
                // Rozbicie na stronie nagród (17.12.2026): gole = typ + atak zawodników + pytania w ataku, obrona = zawodnicy + pytania w obronie.
                $row['tip'] = (int) $sum->tip;
                $row['q_att'] = (int) $sum->q_att;
                $row['players_att'] = $row['boot'] - $row['q_att'];
                $row['q_def'] = (int) $sum->q_def;
                $row['players_def'] = $row['gloves'] - $row['q_def'];
                $row['yellow'] = (int) $sum->yellow;
                $row['red'] = (int) $sum->red;
                $row['cards'] = (int) $sum->cards;
                // Podwójne żółte z sumy punktów: każda daje SECOND_YELLOW_POINTS zamiast dwóch pojedynczych żółtych.
                $row['doubles'] = max(0, intdiv($row['cards'] - self::RED_POINTS * $row['red'] - self::YELLOW_POINTS * $row['yellow'], max(1, self::SECOND_YELLOW_POINTS - 2 * self::YELLOW_POINTS)));
                $row['singles'] = max(0, $row['yellow'] - 2 * $row['doubles']);
                $row['prev'] = [
                    'mvp' => (int) $sum->p_outcomes + (int) $sum->p_attack + (int) $sum->p_defense,
                    'goals' => (int) $sum->p_goals,
                    'boot' => (int) $sum->p_boot,
                    'gloves' => (int) $sum->p_gloves,
                    'cards' => (int) $sum->p_cards,
                    'matches' => (int) $sum->p_matches,
                    'minutes' => 0,
                    'fair' => 0.0,
                    'eligible' => false,
                    'invites' => 0,
                ];
                $row['matches'] = (int) $sum->matches;
                unset($row);
            }

            // Fair Play: punkty za kartki na 1000 minut gry (teraz i bez ostatniej kolejki); próg minut względem najlepszej drużyny.
            $owners = $teams->map(fn (SeasonTeam $t) => ['user_id' => $t->user_id, 'bot_id' => $t->bot_id])->all();
            $played = self::minutes($season->id, $owners, $lastId);
            foreach ($rows as $teamId => &$row) {
                [$row['minutes'], $row['prev']['minutes']] = $played[$teamId] ?? [0, 0];
            }
            unset($row);
            $max = max(array_column($rows, 'minutes'));
            $prevMax = max(array_map(fn (array $row) => $row['prev']['minutes'], $rows));
            foreach ($rows as &$row) {
                $row['fair'] = self::fairValue($row['cards'], $row['minutes']);
                $row['eligible'] = self::fairEligible($row['minutes'], $max);
                $row['prev']['fair'] = self::fairValue($row['prev']['cards'], $row['prev']['minutes']);
                $row['prev']['eligible'] = self::fairEligible($row['prev']['minutes'], $prevMax);
            }
            unset($row);

            // Ambasador: zaproszeni gracze zapraszającego (tylko zespoły graczy, boty nikogo nie zapraszają).
            [$invites, $prevInvites] = self::invites($season, $lastId);
            foreach ($rows as &$row) {
                $userId = (int) $row['user_id'];
                $row['invites'] = $invites[$userId] ?? 0;
                $row['prev']['invites'] = $prevInvites[$userId] ?? 0;
            }
            unset($row);
        }

        return ['last' => $last ? (int) $last->getAttribute('last_number') : null, 'remaining' => $remaining, 'rows' => $rows];
    }

    /**
     * @param  array{last: int|null, remaining: int, rows: array<int, array<string, mixed>>}  $data
     * @return list<array<string, mixed>>
     */
    private static function rank(array $data, string $award): array
    {
        $column = self::AWARDS[$award] ?? 'mvp';
        if ($column === 'fair') {
            return self::rankFair($data);
        }
        $sort = function (array $rows, bool $previous) use ($column): array {
            usort($rows, function (array $a, array $b) use ($column, $previous): int {
                $va = $previous ? $a['prev'][$column] : $a[$column];
                $vb = $previous ? $b['prev'][$column] : $b[$column];

                return [$vb, $a['tier'], $a['position']] <=> [$va, $b['tier'], $b['position']];
            });

            return $rows;
        };

        $rows = array_values($data['rows']);
        // Porównanie tylko, gdy przed ostatnią kolejką już coś było rozliczone.
        $previous = [];
        if (array_filter($rows, fn (array $row) => $row['prev'][$column] > 0) !== []) {
            foreach ($sort($rows, true) as $i => $row) {
                $previous[$row['team_id']] = $i + 1;
            }
        }

        $out = [];
        foreach ($sort($rows, false) as $i => $row) {
            $rank = $i + 1;
            $out[] = ['rank' => $rank, 'value' => $row[$column], 'move' => isset($previous[$row['team_id']]) ? $previous[$row['team_id']] - $rank : null] + $row;
        }

        return $out;
    }

    /**
     * Fair Play: najpierw drużyny w klasyfikacji (mniej punktów na 1000 minut, potem więcej minut, wyższa liga
     * i pozycja), potem pozostałe z rank null.
     *
     * @param  array{last: int|null, remaining: int, rows: array<int, array<string, mixed>>}  $data
     * @return list<array<string, mixed>>
     */
    private static function rankFair(array $data): array
    {
        $sort = function (array $rows, bool $previous): array {
            $rows = array_values(array_filter($rows, fn (array $row) => $previous ? $row['prev']['eligible'] : $row['eligible']));
            usort($rows, function (array $a, array $b) use ($previous): int {
                $fa = $previous ? $a['prev']['fair'] : $a['fair'];
                $fb = $previous ? $b['prev']['fair'] : $b['fair'];

                return [$fa, $b['minutes'], $a['tier'], $a['position']] <=> [$fb, $a['minutes'], $b['tier'], $b['position']];
            });

            return $rows;
        };

        $rows = array_values($data['rows']);
        $previous = [];
        foreach ($sort($rows, true) as $i => $row) {
            $previous[$row['team_id']] = $i + 1;
        }

        $out = [];
        foreach ($sort($rows, false) as $i => $row) {
            $rank = $i + 1;
            $out[] = ['rank' => $rank, 'value' => $row['fair'], 'move' => isset($previous[$row['team_id']]) ? $previous[$row['team_id']] - $rank : null] + $row;
        }

        $outside = array_values(array_filter($rows, fn (array $row) => ! $row['eligible'] && $row['matches'] > 0));
        usort($outside, fn (array $a, array $b) => [$b['minutes'], $a['tier'], $a['position']] <=> [$a['minutes'], $b['tier'], $b['position']]);
        foreach ($outside as $row) {
            $out[] = ['rank' => null, 'value' => $row['fair'], 'move' => null] + $row;
        }

        return $out;
    }
}
