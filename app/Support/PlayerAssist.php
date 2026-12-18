<?php

namespace App\Support;

use App\Models\Automat;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\QuestionAnswer;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pomocnicy szybszej gry dla zwykłych graczy (18.12.2026, etap 1 trybów automatu dla graczy):
 *  - prefs, savePrefs, fillAll: ustawienia asystenta i jeden przycisk „Uzupełnij wszystko” (składy i pytania),
 *  - fillSquad: „Wypełnij skład automatycznie”, czyli dobór zawodników w każdych rozgrywkach według strategii automatów
 *    (Automats::orderBy), tylko na wolne miejsca; wybrani wcześniej zostają, zapis zwykłą drogą (Squad::toggle),
 *  - previousAnswers: odpowiedź i strona gracza z ostatniego razu, gdy w kolejce było to samo pytanie z banku,
 *  - randomSides: losowy podział odpowiedzi na atak i obronę dla graczy, którzy nie chcą wybierać sami.
 */
final class PlayerAssist
{
    /** Strategie przycisku „Wypełnij skład” (podzbiór strategii automatów). */
    public const STRATEGIES = ['experience', 'form', 'least', 'random'];

    /** Zasady dla zmęczonych (plaster): nigdy, tylko na mecze z botem, gdy brakuje innych, jak pozostali. */
    public const TIRED_RULES = ['never', 'bots', 'last', 'always'];

    /** Podział stron pytań: zostaw (jak poprzednio albo ręcznie) albo losuj. */
    public const SIDE_RULES = ['keep', 'random'];

    /**
     * Ustawienia asystenta gracza z domyślnymi wartościami.
     *
     * @return array{strategy: string, tired: string, like_before: bool, sides: string}
     */
    public static function prefs(User $user): array
    {
        $saved = is_array($user->assist_prefs) ? $user->assist_prefs : [];

        return [
            'strategy' => in_array($saved['strategy'] ?? null, self::STRATEGIES, true) ? $saved['strategy'] : 'experience',
            'tired' => in_array($saved['tired'] ?? null, self::TIRED_RULES, true) ? $saved['tired'] : 'bots',
            'like_before' => (bool) ($saved['like_before'] ?? true),
            'sides' => in_array($saved['sides'] ?? null, self::SIDE_RULES, true) ? $saved['sides'] : 'keep',
        ];
    }

    /**
     * Zapisuje ustawienia asystenta (nieznane wartości wracają do domyślnych).
     *
     * @param  array<string, mixed>  $prefs
     * @return array{strategy: string, tired: string, like_before: bool, sides: string}
     */
    public static function savePrefs(User $user, array $prefs): array
    {
        $user->assist_prefs = array_intersect_key($prefs, array_flip(['strategy', 'tired', 'like_before', 'sides']));
        $clean = self::prefs($user);
        $user->assist_prefs = $clean;
        $user->save();

        return $clean;
    }

    /**
     * Jeden przycisk: wolne miejsca w składach, a potem puste odpowiedzi jak poprzednio i strony pytań według ustawień.
     *
     * @param  array{strategy: string, tired: string, like_before: bool, sides: string}  $prefs
     * @return array{players: int, answers: int, sides: int}
     */
    public static function fillAll(User $user, Matchday $matchday, array $prefs): array
    {
        $players = self::fillSquad($user, $matchday, $prefs['strategy'], $prefs['tired']);
        $answers = 0;
        $sides = 0;

        foreach (PlayerCompetitions::entryTypes($user->id, $matchday->season_id, $matchday->number) as $set) {
            $questions = Questions::for($matchday, $set->value)->where('voided', false)->values();
            if ($questions->isEmpty()) {
                continue;
            }

            $mine = Questions::answers($user->id, $matchday)->get($set->value, collect());

            try {
                if ($prefs['like_before']) {
                    foreach (self::previousAnswers($user->id, $matchday, $questions) as $questionId => $previous) {
                        $question = $questions->firstWhere('id', $questionId);
                        if (! $question || $mine->has($questionId)) {
                            continue;
                        }
                        Questions::answer($user, $question, $previous['answer']);
                        if (in_array($previous['side'], QuestionAnswer::SIDES, true)) {
                            Questions::side($user, $question, $previous['side']);
                        }
                        $answers++;
                    }
                }

                if ($prefs['sides'] === 'random') {
                    $answeredIds = Questions::answers($user->id, $matchday)->get($set->value, collect())->keys();
                    $answered = $questions->whereIn('id', $answeredIds)->values();
                    foreach (self::randomSides($answered) as $questionId => $side) {
                        Questions::side($user, $answered->firstWhere('id', $questionId), $side);
                        $sides++;
                    }
                }
            } catch (DomainException) {
                // Pytania tych rozgrywek są już zamknięte: zostawiamy je bez zmian.
            }
        }

        return ['players' => $players, 'answers' => $answers, 'sides' => $sides];
    }

    /**
     * Dobiera zawodników na wolne miejsca w każdych rozgrywkach gracza w tej kolejce. Zwraca, ilu dodał.
     * Zawodnik trafia tylko do jednych rozgrywek; bez niedostępnych i odpoczywających. Zmęczeni według $tired:
     * never (pomijani), bots (tylko w rozgrywkach, gdzie rywalem jest bot), last (na końcu kolejki), always (jak inni).
     */
    public static function fillSquad(User $user, Matchday $matchday, string $strategy, string $tired = 'never'): int
    {
        $strategy = in_array($strategy, self::STRATEGIES, true) ? $strategy : 'experience';
        $tired = in_array($tired, self::TIRED_RULES, true) ? $tired : 'never';
        $max = max(0, Designation::value('max_players'));
        $picks = Squad::picks($user->id, null, $matchday);
        $used = array_merge(...array_values(array_map(fn ($ids) => array_map('intval', $ids), $picks ?: [[]])));
        $pool = array_values(array_diff(Automats::squadOrder($user, $matchday), $used));
        // Zmęczeni: zablokowani tylko „miękko”, w kolejności jak cała kadra (dostępni, od doświadczenia).
        $tiredIds = array_keys(array_filter(Squad::locks($user->id, null, $matchday), fn (int $freeAt) => Squad::isTired($freeAt, $matchday)));
        $tiredPool = $tired === 'never' ? [] : array_values(array_diff(
            Squad::available()->pluck('id')->map(fn ($id) => (int) $id)->intersect($tiredIds)->all(),
            $used,
        ));
        // Losowo: ziarno z kolejki i gracza, więc ponowne kliknięcie daje to samo (automat bez zapisu, tylko do ziarna).
        $seed = new Automat;
        $seed->id = $user->id;
        $fresh = Automats::orderBy($strategy, $pool, $seed, $matchday);
        $mixed = Automats::orderBy($strategy, array_merge($pool, $tiredPool), $seed, $matchday);
        $tiredOrdered = Automats::orderBy($strategy, $tiredPool, $seed, $matchday);
        $opponents = $tired === 'bots' ? Automats::opponents($user, $matchday) : [];
        $taken = [];
        $added = 0;

        foreach (PlayerCompetitions::types($user->id, $matchday->season_id, $matchday->number) as $set) {
            $vsBots = ($opponents[$set->value] ?? []) !== [] && collect($opponents[$set->value])->every(fn (array $rival) => $rival['bot']);
            $ordered = match ($tired) {
                'always' => $mixed,
                'last' => array_merge($fresh, $tiredOrdered),
                'bots' => $vsBots ? $mixed : $fresh,
                default => $fresh,
            };
            $need = $max - count($picks[$set->value] ?? []);

            foreach ($ordered as $playerId) {
                if ($need <= 0) {
                    break;
                }
                if (isset($taken[$playerId])) {
                    continue;
                }
                $taken[$playerId] = true;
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
}
