<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Wyrocznia (16.12.2026): skuteczność odpowiedzi na pytania kolejek w sezonie (trafione / rozstrzygnięte odpowiedzi).
 * Liczą się tylko pytania z wpisaną prawidłową odpowiedzią i nieunieważnione. Żeby ktoś z dwiema trafnymi odpowiedziami
 * nie wygrał ze 100%, w klasyfikacji są tylko gracze z co najmniej need() odpowiedzi: SHARE odpowiedzi najaktywniejszego
 * gracza sezonu, ale nie mniej niż MIN_ANSWERS. Remis: więcej trafień, potem wyższa liga i pozycja.
 * Używa: AwardRace (zakładka na stronie nagród), AwardHallOfFame (trofeum po sezonie, bez punktów Hall of Fame)
 * i panel „Typy kolejki” (filtr top 10/20/50 najlepiej odpowiadających).
 */
final class Oracle
{
    public const KEY = 'oracle';

    /** Najmniej rozstrzygniętych odpowiedzi do klasyfikacji. */
    public const MIN_ANSWERS = 15;

    /** Część odpowiedzi najaktywniejszego gracza sezonu potrzebna do klasyfikacji. */
    public const SHARE = 0.6;

    /**
     * Rozstrzygnięte odpowiedzi graczy w sezonie: user_id => [odpowiedzi, trafienia]; $before: tylko kolejki o numerze mniejszym.
     *
     * @return array<int, array{answered: int, hits: int}>
     */
    public static function stats(int $seasonId, ?int $before = null): array
    {
        $rows = DB::table('question_answers')
            ->join('matchday_questions', 'matchday_questions.id', '=', 'question_answers.matchday_question_id')
            ->join('matchdays', 'matchdays.id', '=', 'matchday_questions.matchday_id')
            ->where('matchdays.season_id', $seasonId)
            ->whereNotNull('matchday_questions.correct')
            ->where('matchday_questions.voided', false)
            ->when($before !== null, fn ($q) => $q->where('matchdays.number', '<', $before))
            ->groupBy('question_answers.user_id')
            ->selectRaw('question_answers.user_id as user_id, count(*) as answered, sum(case when question_answers.answer = matchday_questions.correct then 1 else 0 end) as hits')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->user_id] = ['answered' => (int) $row->answered, 'hits' => (int) $row->hits];
        }

        return $out;
    }

    /**
     * Ile odpowiedzi trzeba do klasyfikacji przy takich statystykach.
     *
     * @param  array<int, array{answered: int, hits: int}>  $stats
     */
    public static function need(array $stats): int
    {
        $max = $stats === [] ? 0 : max(array_column($stats, 'answered'));

        return max(self::MIN_ANSWERS, (int) ceil(self::SHARE * $max));
    }

    /** Skuteczność w procentach z dwoma miejscami po przecinku (od 17.12.2026). */
    public static function accuracy(int $hits, int $answered): float
    {
        return $answered > 0 ? round($hits * 100 / $answered, 2) : 0.0;
    }
}
