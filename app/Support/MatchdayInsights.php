<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Models\DesignatedPlayer;
use App\Models\Matchday;
use App\Models\Tip;
use Carbon\CarbonInterface;

/**
 * Okno meczu Lecha na stronie wyników i typowanie premium: ciekawostki o typach graczy.
 * Liczymy tylko typy graczy (bez botów). Statystyki typów pokazujemy tylko premium.
 */
final class MatchdayInsights
{
    /**
     * Statystyki typów kolejki. Po wyniku dochodzą trafienia i najczęstsze wyniki.
     *
     * @return array{count: int, lech: int, draw: int, opponent: int, avg_lech: ?float, avg_opponent: ?float,
     *   exact: ?int, outcome: ?int, diff: ?int, popular: array<int, array{score: string, count: int}>, exact_count: ?int}
     */
    public static function tips(Matchday $matchday): array
    {
        $tips = Tip::where('matchday_id', $matchday->id)->get(['lech_goals', 'opponent_goals']);
        $count = $tips->count();
        $played = $matchday->lech_goals !== null && $matchday->opponent_goals !== null;

        $out = [
            'count' => $count,
            'lech' => $tips->filter(fn (Tip $t) => $t->lech_goals > $t->opponent_goals)->count(),
            'draw' => $tips->filter(fn (Tip $t) => $t->lech_goals === $t->opponent_goals)->count(),
            'opponent' => $tips->filter(fn (Tip $t) => $t->lech_goals < $t->opponent_goals)->count(),
            'avg_lech' => $count > 0 ? round((float) $tips->avg('lech_goals'), 1) : null,
            'avg_opponent' => $count > 0 ? round((float) $tips->avg('opponent_goals'), 1) : null,
            'exact' => null, 'outcome' => null, 'diff' => null, 'exact_count' => null,
            // Najczęstsze typy (do trzech), od najpopularniejszego, w kolejności gospodarz:gość.
            'popular' => $tips->countBy(fn (Tip $t) => $matchday->orderScore($t->lech_goals, $t->opponent_goals))
                ->sortDesc()
                ->take(3)
                ->map(fn (int $n, string $score) => ['score' => $score, 'count' => $n])
                ->values()
                ->all(),
        ];

        if ($played && $count > 0) {
            $results = $tips->map(fn (Tip $t) => Scoring::tip($t->lech_goals, $t->opponent_goals, (int) $matchday->lech_goals, (int) $matchday->opponent_goals));
            $out['exact_count'] = $results->where('exact', true)->count();
            $out['exact'] = self::percent($out['exact_count'], $count);
            $out['outcome'] = self::percent($results->where('outcome', true)->count(), $count);
            $out['diff'] = self::percent($results->where('diff', true)->count(), $count);
        }

        return $out;
    }

    /**
     * Wiara kibiców w czasie (grafika kolejki): udział typów na zwycięstwo Lecha, remis i rywala wśród typów oddanych
     * do danej chwili, w POINTS równych odstępach od pierwszego do ostatniego typu. Typ liczy się od chwili pierwszego
     * zapisu (created_at) z obecnym wynikiem; zmiany typu w trakcie nie są zapisywane. Pusta tablica przy mniej niż 2 typach.
     *
     * @return array{points: list<array{0: int, 1: int, 2: int}>, from: CarbonInterface, to: CarbonInterface, count: int}|array{}
     */
    public static function belief(Matchday $matchday, int $points = 24): array
    {
        $tips = Tip::where('matchday_id', $matchday->id)->whereNotNull('created_at')->orderBy('created_at')
            ->get(['lech_goals', 'opponent_goals', 'created_at']);
        if ($tips->count() < 2) {
            return [];
        }
        /** @var list<Tip> $list */
        $list = $tips->values()->all();
        $from = $list[0]->created_at;
        $to = $list[count($list) - 1]->created_at;
        if ($from === null || $to === null) {
            return [];
        }
        $span = max(1, $to->getTimestamp() - $from->getTimestamp());
        $out = [];
        $counts = [0, 0, 0];
        $i = 0;
        for ($p = 0; $p < $points; $p++) {
            $until = $from->getTimestamp() + (int) round($span * ($p + 1) / $points);
            while ($i < count($list) && ($list[$i]->created_at?->getTimestamp() ?? 0) <= $until) {
                $t = $list[$i];
                $counts[$t->lech_goals > $t->opponent_goals ? 0 : ($t->lech_goals === $t->opponent_goals ? 1 : 2)]++;
                $i++;
            }
            $sum = max(1, array_sum($counts));
            $lech = (int) round($counts[0] * 100 / $sum);
            $draw = (int) round($counts[1] * 100 / $sum);
            $out[] = [$lech, $draw, max(0, 100 - $lech - $draw)];
        }

        return ['points' => $out, 'from' => $from, 'to' => $to, 'count' => $tips->count()];
    }

    /**
     * Najczęściej wybierani zawodnicy w kolejce, osobno w każdym typie rozgrywek (tylko składy graczy, bez botów):
     * do trzech na typ, z liczbą klubów i procentem graczy, którzy coś wystawili w tym typie.
     *
     * @return array<string, array{label: string, clubs: int, top: array<int, array{name: string, position: string, count: int, percent: ?int}>}>
     */
    public static function players(Matchday $matchday): array
    {
        $picks = DesignatedPlayer::with('player:id,name,position')->where('matchday_id', $matchday->id)->whereNotNull('user_id')
            ->get(['user_id', 'score_set', 'lech_player_id']);
        $out = [];

        foreach ([CompetitionType::League, CompetitionType::Cup, CompetitionType::Champions, CompetitionType::Legends] as $set) {
            $inSet = $picks->filter(fn (DesignatedPlayer $p) => $p->score_set === $set);
            $clubs = $inSet->pluck('user_id')->unique()->count();

            $out[$set->value] = [
                'label' => $set->scoreSetLabel(),
                'clubs' => $clubs,
                'top' => $inSet->groupBy('lech_player_id')
                    ->sortByDesc(fn ($group) => $group->count())
                    ->take(3)
                    ->map(fn ($group) => [
                        'name' => (string) $group->first()->player?->name,
                        'position' => (string) $group->first()->player?->position->short(),
                        'count' => $group->count(),
                        'percent' => self::percent($group->count(), $clubs),
                    ])
                    ->values()
                    ->all(),
            ];
        }

        return $out;
    }

    /** Procent zaokrąglony do całości, null przy braku danych. */
    private static function percent(int $part, int $total): ?int
    {
        return $total > 0 ? (int) round($part / $total * 100) : null;
    }
}
