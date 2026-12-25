<?php

namespace App\Support;

use App\Actions\Seasons\AwardHallOfFame;
use App\Enums\MatchdayStatus;
use App\Models\HallOfFameAward;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Trofea pór roku (25.12.2026): kto w danej porze roku zbierze najwięcej punktów z samych typów (0–3 za mecz: rezultat,
 * różnica bramek, dokładny wynik, bez bonusów za skład i pytania), dostaje trofeum: Wiosenny Pąk, Letnie Słońce,
 * Złoty Liść albo Zimowy Kryształ. Pory roku to pełne miesiące: wiosna marzec–maj, lato czerwiec–sierpień,
 * jesień wrzesień–listopad, zima grudzień–luty (zima 2026 = grudzień 2026 – luty 2027). O porze decyduje data meczu
 * kolejki (kickoff_at), więc pora roku może obejmować kolejki z dwóch sezonów gry.
 * Remis: więcej dokładnych wyników, potem więcej trafionych różnic bramek, a dalej trofeum dostają wszyscy ex aequo.
 * Tylko gracze (bez botów), trofeum do gabloty bez punktów Hall of Fame.
 * Trofeum należy do sezonu gry, w którym rozegrano ostatnią kolejkę tej pory roku (homeSeasonId), i pojawia się
 * dopiero po końcu pory roku: AwardHallOfFame dopisuje je przy przeliczeniu tego sezonu, a polecenie
 * „trophies:year-seasons” (codziennie) przelicza ten sezon, jeśli pora roku skończyła się już po jego ostatniej kolejce.
 */
final class YearSeasons
{
    /** Pora roku => klucz trofeum (HallOfFame::trophies, ikona w panelu Hall of Fame). */
    public const TROPHIES = [
        'spring' => 'season_spring',
        'summer' => 'season_summer',
        'autumn' => 'season_autumn',
        'winter' => 'season_winter',
    ];

    /** Pierwszy miesiąc pory roku. */
    private const START_MONTH = ['spring' => 3, 'summer' => 6, 'autumn' => 9, 'winter' => 12];

    /** @return array<string, string> klucz trofeum => nazwa */
    public static function labels(): array
    {
        return [
            'season_spring' => __('Spring Bud'),
            'season_summer' => __('Summer Sun'),
            'season_autumn' => __('Golden Leaf'),
            'season_winter' => __('Winter Crystal'),
        ];
    }

    /** Czy klucz to trofeum pory roku? */
    public static function isTrophy(?string $key): bool
    {
        return $key !== null && in_array($key, self::TROPHIES, true);
    }

    /**
     * Pora roku, w której wypada data.
     *
     * @return array{season: string, year: int, trophy: string, start: CarbonImmutable, end: CarbonImmutable}
     */
    public static function periodAt(CarbonInterface $at): array
    {
        $at = CarbonImmutable::instance($at)->setTimezone(config('app.timezone'));
        $month = (int) $at->month;
        $season = match (true) {
            $month >= 3 && $month <= 5 => 'spring',
            $month >= 6 && $month <= 8 => 'summer',
            $month >= 9 && $month <= 11 => 'autumn',
            default => 'winter',
        };
        // Styczeń i luty należą do zimy, która zaczęła się w grudniu poprzedniego roku.
        $year = $season === 'winter' && $month <= 2 ? $at->year - 1 : $at->year;

        return self::period($season, (int) $year);
    }

    /**
     * Pora roku o danym roku rozpoczęcia; end to pierwsza chwila następnej pory (bez niej).
     *
     * @return array{season: string, year: int, trophy: string, start: CarbonImmutable, end: CarbonImmutable}
     */
    public static function period(string $season, int $year): array
    {
        $start = CarbonImmutable::create($year, self::START_MONTH[$season], 1, 0, 0, 0, config('app.timezone'));

        return ['season' => $season, 'year' => $year, 'trophy' => self::TROPHIES[$season], 'start' => $start, 'end' => $start->addMonths(3)];
    }

    /**
     * Bieżąca pora roku (wyścig o nagrody).
     *
     * @return array{season: string, year: int, trophy: string, start: CarbonImmutable, end: CarbonImmutable}
     */
    public static function current(?CarbonInterface $now = null): array
    {
        return self::periodAt($now ?? now());
    }

    /**
     * Nazwa pory roku z rokiem, np. „zima 2026/27”, „wiosna 2027”.
     *
     * @param  array{season: string, year: int}  $period
     */
    public static function periodLabel(array $period): string
    {
        $names = ['spring' => __('spring'), 'summer' => __('summer'), 'autumn' => __('autumn'), 'winter' => __('winter')];
        $year = $period['season'] === 'winter' ? $period['year'].'/'.substr((string) ($period['year'] + 1), -2) : (string) $period['year'];

        return $names[$period['season']].' '.$year;
    }

    /**
     * Opis zakładki bieżącej pory roku w wyścigu o nagrody (AwardRace::meta).
     *
     * @return array{label: string, icon: string, grad: string, short: string, rule: string, unit: string}
     */
    public static function raceMeta(?CarbonInterface $now = null): array
    {
        $period = self::current($now);
        $grad = ['spring' => 'from-green-600 to-emerald-400', 'summer' => 'from-orange-500 to-yellow-400',
            'autumn' => 'from-red-900 to-amber-700', 'winter' => 'from-sky-500 to-sky-200'][$period['season']];
        $months = ['spring' => __('March – May'), 'summer' => __('June – August'), 'autumn' => __('September – November'), 'winter' => __('December – February')][$period['season']];

        return [
            'label' => self::labels()[$period['trophy']],
            'icon' => 'calendar-days',
            'grad' => $grad,
            'short' => __('Points for the tip: :period', ['period' => self::periodLabel($period)]),
            'rule' => __('The most points for the tip (0–3 per match: outcome, goal difference, exact score) in the matches of :period (:months). Every season of the year is counted from zero. On a tie more exact scores win, then more correct goal differences; if still level, everyone tied gets the trophy. Players only, without bots. The trophy goes to the trophy cabinet when the season of the year ends, without Hall of Fame points.', ['period' => self::periodLabel($period), 'months' => $months]),
            'unit' => __('Pts'),
        ];
    }

    /**
     * Klasyfikacja pory roku: rozegrane kolejki z meczem w tej porze, typy graczy (jeden wpis na kolejkę, choć gracz
     * ma wynik w kilku typach rozgrywek). Kolejność: punkty, dokładne wyniki, trafione różnice; rank wspólny przy
     * pełnym remisie.
     *
     * @param  array{start: CarbonInterface, end: CarbonInterface}  $period
     * @return list<array{user_id: int, points: int, exact: int, diff: int, tips: int, rank: int}>
     */
    public static function ranking(array $period): array
    {
        $perMatchday = DB::table('team_scores')
            ->join('matchdays', 'matchdays.id', '=', 'team_scores.matchday_id')
            ->whereNotNull('matchdays.season_id')
            ->where('matchdays.status', MatchdayStatus::Played->value)
            ->where('matchdays.kickoff_at', '>=', $period['start']->format('Y-m-d H:i:s'))
            ->where('matchdays.kickoff_at', '<', $period['end']->format('Y-m-d H:i:s'))
            ->whereNotNull('team_scores.user_id')
            ->where('team_scores.has_tip', true)
            ->groupBy('team_scores.matchday_id', 'team_scores.user_id')
            ->selectRaw('team_scores.user_id as user_id, max(team_scores.tip_points) as points,
                max(case when team_scores.exact_hit then 1 else 0 end) as exact,
                max(case when team_scores.diff_hit then 1 else 0 end) as diff')
            ->get();

        $users = [];
        foreach ($perMatchday as $row) {
            $id = (int) $row->user_id;
            $users[$id] ??= ['user_id' => $id, 'points' => 0, 'exact' => 0, 'diff' => 0, 'tips' => 0, 'rank' => 0];
            $users[$id]['points'] += (int) $row->points;
            $users[$id]['exact'] += (int) $row->exact;
            $users[$id]['diff'] += (int) $row->diff;
            $users[$id]['tips']++;
        }

        $rows = array_values($users);
        usort($rows, fn ($a, $b) => [$b['points'], $b['exact'], $b['diff'], $a['user_id']] <=> [$a['points'], $a['exact'], $a['diff'], $b['user_id']]);

        $previous = null;
        foreach ($rows as $i => &$row) {
            $key = [$row['points'], $row['exact'], $row['diff']];
            $row['rank'] = $key === $previous ? $rows[$i - 1]['rank'] : $i + 1;
            $previous = $key;
        }
        unset($row);

        return $rows;
    }

    /**
     * Zdobywcy trofeum pory roku: wszyscy z 1. miejsca klasyfikacji, o ile mają jakiekolwiek punkty.
     *
     * @param  array{start: CarbonInterface, end: CarbonInterface}  $period
     * @return list<array{user_id: int, points: int, exact: int, diff: int, tips: int, rank: int}>
     */
    public static function winners(array $period): array
    {
        return array_values(array_filter(self::ranking($period), fn ($row) => $row['rank'] === 1 && $row['points'] > 0));
    }

    /**
     * Sezon gry, do którego należy trofeum pory roku: sezon ostatniej rozegranej kolejki z meczem w tej porze.
     *
     * @param  array{start: CarbonInterface, end: CarbonInterface}  $period
     */
    public static function homeSeasonId(array $period): ?int
    {
        $id = Matchday::query()
            ->whereNotNull('season_id')
            ->where('status', MatchdayStatus::Played)
            ->where('kickoff_at', '>=', $period['start'])
            ->where('kickoff_at', '<', $period['end'])
            ->orderByDesc('kickoff_at')
            ->value('season_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Wpisy trofeów pór roku dla sezonu gry (dla AwardHallOfFame): zakończone pory roku, których ostatnia kolejka
     * należy do tego sezonu.
     *
     * @return list<array{trophy: string, user_id: int, team_id: int|null, meta: array<string, mixed>}>
     */
    public static function awardsFor(Season $season, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $periods = [];
        $kickoffs = Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Played)->whereNotNull('kickoff_at')->pluck('kickoff_at');
        foreach ($kickoffs as $kickoff) {
            $period = self::periodAt($kickoff instanceof CarbonInterface ? $kickoff : CarbonImmutable::parse((string) $kickoff));
            $periods[$period['season'].$period['year']] = $period;
        }

        $out = [];
        foreach ($periods as $period) {
            if ($period['end']->greaterThan($now) || self::homeSeasonId($period) !== $season->id) {
                continue; // pora roku trwa albo jej ostatnia kolejka była w innym sezonie
            }
            foreach (self::winners($period) as $winner) {
                $teamId = SeasonTeam::where('season_id', $season->id)->where('user_id', $winner['user_id'])->value('id');
                $out[] = [
                    'trophy' => $period['trophy'],
                    'user_id' => $winner['user_id'],
                    'team_id' => $teamId === null ? null : (int) $teamId,
                    'meta' => [
                        'period' => $period['season'].' '.$period['year'],
                        'points' => $winner['points'], 'exact' => $winner['exact'], 'diff' => $winner['diff'], 'tips' => $winner['tips'],
                    ],
                ];
            }
        }

        return $out;
    }

    /**
     * Dla polecenia „trophies:year-seasons”: wszystkie zakończone pory roku od pierwszej rozegranej kolejki gry (także te
     * sprzed wgrania trofeów). Jeśli pora miała zdobywcę, a jej trofeum nie jest jeszcze zapisane w sezonie ostatniej
     * kolejki, przelicza Hall of Fame tego sezonu (raz na sezon, przeliczenie obejmuje wszystkie jego pory).
     *
     * @return int liczba przeliczonych sezonów
     */
    public static function settleEnded(?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $first = Matchday::whereNotNull('season_id')->where('status', MatchdayStatus::Played)->whereNotNull('kickoff_at')->min('kickoff_at');
        if ($first === null) {
            return 0;
        }

        $done = [];
        $period = self::periodAt(CarbonImmutable::parse((string) $first, config('app.timezone')));
        while ($period['end']->lessThanOrEqualTo($now)) {
            $seasonId = self::homeSeasonId($period);
            if ($seasonId !== null && ! isset($done[$seasonId]) && self::winners($period) !== []) {
                $saved = HallOfFameAward::where('season_id', $seasonId)->where('trophy', $period['trophy'])->get()
                    ->contains(fn (HallOfFameAward $award) => ($award->meta['period'] ?? null) === $period['season'].' '.$period['year']);
                if (! $saved && ($season = Season::find($seasonId))) {
                    app(AwardHallOfFame::class)->handle($season);
                    $done[$seasonId] = true;
                }
            }
            $period = self::periodAt($period['end']);
        }

        return count($done);
    }
}
