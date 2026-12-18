<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Models\Automat;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pomocnicy szybszej gry dla zwykłych graczy (18.12.2026, etap 1 trybów automatu dla graczy):
 *  - fillSquad: „Wypełnij skład automatycznie”, czyli dobór zawodników w każdych rozgrywkach według strategii automatów
 *    (Automats::orderBy), tylko na wolne miejsca; wybrani wcześniej zostają, zapis zwykłą drogą (Squad::toggle),
 *  - previousAnswers: odpowiedź i strona gracza z ostatniego razu, gdy w kolejce było to samo pytanie z banku,
 *  - randomSides: losowy podział odpowiedzi na atak i obronę dla graczy, którzy nie chcą wybierać sami.
 */
final class PlayerAssist
{
    /** Strategie przycisku „Wypełnij skład” (podzbiór strategii automatów). */
    public const STRATEGIES = ['experience', 'form', 'least', 'random'];

    /**
     * Dobiera zawodników na wolne miejsca w każdych rozgrywkach gracza w tej kolejce. Zwraca, ilu dodał.
     * Zawodnik trafia tylko do jednych rozgrywek; bez niedostępnych, odpoczywających i zmęczonych.
     */
    public static function fillSquad(User $user, Matchday $matchday, string $strategy): int
    {
        $strategy = in_array($strategy, self::STRATEGIES, true) ? $strategy : 'experience';
        $max = max(0, Designation::value('max_players'));
        $picks = Squad::picks($user->id, null, $matchday);
        $used = array_merge(...array_values(array_map(fn ($ids) => array_map('intval', $ids), $picks ?: [[]])));
        $pool = array_values(array_diff(Automats::squadOrder($user, $matchday), $used));
        // Losowo: ziarno z kolejki i gracza, więc ponowne kliknięcie daje to samo (automat bez zapisu, tylko do ziarna).
        $seed = new Automat;
        $seed->id = $user->id;
        $ordered = Automats::orderBy($strategy, $pool, $seed, $matchday);
        $added = 0;

        foreach (PlayerCompetitions::types($user->id, $matchday->season_id, $matchday->number) as $set) {
            $need = $max - count($picks[$set->value] ?? []);
            while ($need > 0 && $ordered !== []) {
                $playerId = array_shift($ordered);
                try {
                    Squad::toggle($user, $matchday, $set, $playerId);
                    $need--;
                    $added++;
                } catch (DomainException) {
                    // Zawodnik nie pasuje do tych rozgrywek (np. reguła składu): bierzemy następnego.
                }
            }
        }

        return $added;
    }

    /**
     * Odpowiedzi gracza z ostatniego razu, gdy w kolejce było to samo pytanie z banku (inne, wcześniejsze kolejki).
     *
     * @param  Collection<int, MatchdayQuestion>  $questions
     * @return array<int, array{answer: bool, side: string}> id pytania tej kolejki => poprzednia odpowiedź
     */
    public static function previousAnswers(int $userId, Matchday $matchday, Collection $questions): array
    {
        $templates = $questions->pluck('question_template_id', 'id')->filter();
        if ($templates->isEmpty()) {
            return [];
        }

        $rows = DB::table('question_answers')
            ->join('matchday_questions', 'matchday_questions.id', '=', 'question_answers.matchday_question_id')
            ->where('question_answers.user_id', $userId)
            ->where('matchday_questions.matchday_id', '!=', $matchday->id)
            ->whereIn('matchday_questions.question_template_id', $templates->unique()->values())
            ->orderByDesc('question_answers.updated_at')
            ->get(['matchday_questions.question_template_id as template', 'question_answers.answer', 'question_answers.side']);

        $latest = [];
        foreach ($rows as $row) {
            $latest[(int) $row->template] ??= ['answer' => (bool) $row->answer, 'side' => (string) $row->side];
        }

        $previous = [];
        foreach ($templates as $questionId => $templateId) {
            if (isset($latest[(int) $templateId])) {
                $previous[(int) $questionId] = $latest[(int) $templateId];
            }
        }

        return $previous;
    }

    /**
     * Losowy podział pytań z odpowiedzią na atak i obronę: połowa (w górę) do ataku, reszta do obrony.
     *
     * @param  Collection<int, MatchdayQuestion>  $answered  pytania z odpowiedzią gracza
     * @return array<int, string> id pytania => 'attack' albo 'defense'
     */
    public static function randomSides(Collection $answered): array
    {
        $ids = $answered->pluck('id')->map(fn ($id) => (int) $id)->shuffle()->values();
        $attack = (int) ceil($ids->count() / 2);
        $sides = [];
        foreach ($ids as $index => $id) {
            $sides[$id] = $index < $attack ? 'attack' : 'defense';
        }

        return $sides;
    }

    /** Nazwa strategii przycisku „Wypełnij skład”. */
    public static function strategyLabel(string $strategy): string
    {
        return Automat::strategyLabels()[$strategy] ?? $strategy;
    }

    /** Czy gracz może coś dobrać: rozgrywki w kolejce i wolne miejsca. */
    public static function hasFreeSlots(User $user, Matchday $matchday): bool
    {
        $max = Designation::value('max_players');
        $picks = Squad::picks($user->id, null, $matchday);

        return collect(PlayerCompetitions::types($user->id, $matchday->season_id, $matchday->number))
            ->contains(fn (CompetitionType $set) => count($picks[$set->value] ?? []) < $max);
    }
}
