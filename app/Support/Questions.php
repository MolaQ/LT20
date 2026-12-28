<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\MatchCompetition;
use App\Enums\MatchdayStatus;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\QuestionAnswer;
use App\Models\QuestionTemplate;
use App\Models\Season;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pytania w kolejce (zasady przebudowy 2.0, decyzje MolaQ z 9.11.2026 i 13.11.2026):
 *  - każdy typ rozgrywek (liga, Puchar Polski, puchary europejskie, Liga Legend) ma w kolejce osobny zestaw
 *    najwyżej PER_SET pytań tak/nie; admin układa je z banku (question_templates), a jedno pytanie z banku
 *    trafia w kolejce najwyżej do jednego zestawu,
 *  - gracz odpowiada na pytania zestawów rozgrywek, w których jeszcze gra; może pominąć dowolne pytanie,
 *    a każde, na które odpowiada, oznacza jako atak (OF) albo obrona (DEF),
 *  - trafione pytanie ataku = +1 do ataku, trafione pytanie obrony = +1 do obrony w tych rozgrywkach,
 *  - pudło zeruje bonus tylko swojej strony w tych rozgrywkach: pudło w pytaniu ataku zeruje atak z pytań,
 *    pudło w pytaniu obrony zeruje obronę z pytań (decyzja MolaQ z 19.11.2026; zawodnicy liczą się dalej),
 *  - pytanie unieważnione (voided) nie liczy się nikomu i niczego nie zeruje.
 */
final class Questions
{
    /** Najwięcej pytań w zestawie jednego typu rozgrywek. */
    public const PER_SET = 5;

    /**
     * Etapy rozstrzygnięcia pytań, po kolei: najwcześniejszy moment meczu, w którym znamy odpowiedź
     * (question_templates.settles_at). Domyślnie „koniec meczu”.
     * „W trakcie meczu” (in_play): odpowiedź może paść w dowolnej chwili (np. 350 podań Lecha), więc pytanie
     * jest do rozstrzygnięcia od pierwszego gwizdka.
     */
    public const STAGES = ['pre_match', 'in_play', 'first_half', 'half_time', 'second_half', 'full_time', 'et_first_half', 'et_second_half', 'penalties'];

    public const DEFAULT_STAGE = 'full_time';

    /** Etykieta etapu rozstrzygnięcia. */
    public static function stageLabel(?string $stage): string
    {
        return match ($stage) {
            'pre_match' => __('Before the match'),
            'in_play' => __('During the match'),
            'first_half' => __('1st half'),
            'half_time' => __('Half-time'),
            'second_half' => __('2nd half'),
            'et_first_half' => __('1st half of extra time'),
            'et_second_half' => __('2nd half of extra time'),
            'penalties' => __('Penalty shootout'),
            default => __('Full time'),
        };
    }

    /** Pozycja etapu na liście (nieznany = koniec meczu). */
    public static function stageIndex(?string $stage): int
    {
        $index = array_search($stage, self::STAGES, true);

        return $index === false ? (int) array_search(self::DEFAULT_STAGE, self::STAGES, true) : (int) $index;
    }

    /**
     * Do którego etapu pytania da się już rozstrzygnąć w trwającym meczu, albo null, gdy meczu nie ma na żywo
     * (przed gwizdkiem i po przeliczeniu panel pokazuje wszystkie pytania).
     * Etap meczu z LiveScore: dogrywka odsłania obie jej połowy, „koniec meczu” wszystko, łącznie z karnymi.
     * Bez dogrywki zegar sam nie dochodzi do końca, więc 45 minut po początku drugiej połowy traktujemy ją jak koniec meczu.
     */
    public static function stageNow(Matchday $matchday): ?string
    {
        if (! LiveScore::isLive($matchday)) {
            return null;
        }

        $phase = LiveScore::phase($matchday);
        // Druga połowa z zegara (bez etapu ustawionego na sztywno): 45 minut od jej początku liczymy jak koniec meczu.
        $clock = $phase === 'second_half' ? LiveScore::clock($matchday) : null;
        if ($clock !== null && now()->getTimestamp() - $clock['from'] >= 45 * 60) {
            return 'full_time';
        }

        return match ($phase) {
            'half_time' => 'half_time',
            'second_half' => 'second_half',
            'extra_time' => 'et_second_half',
            'full_time' => 'penalties',
            default => 'first_half',
        };
    }

    /**
     * Pytania kolejki: wszystkie albo jednego zestawu.
     *
     * @return Collection<int, MatchdayQuestion>
     */
    public static function for(Matchday $matchday, ?string $set = null): Collection
    {
        return MatchdayQuestion::where('matchday_id', $matchday->id)
            ->when($set !== null, fn ($q) => $q->where('score_set', $set))
            ->orderBy('position')->get();
    }

    /**
     * Typy rozgrywek z osobnymi zestawami pytań (wartości score_set).
     *
     * @return list<string>
     */
    public static function sets(): array
    {
        return [CompetitionType::League->value, CompetitionType::Cup->value, CompetitionType::Champions->value, CompetitionType::Legends->value];
    }

    /** Nazwa zestawu, np. „Ligi i Liga podwórkowa”. */
    public static function setLabel(string $set): string
    {
        return CompetitionType::from($set)->scoreSetLabel();
    }

    /**
     * Odpowiedzi gracza w kolejce: typ rozgrywek => (id pytania => odpowiedź).
     *
     * @return Collection<string, Collection<int, QuestionAnswer>>
     */
    public static function answers(int $userId, Matchday $matchday): Collection
    {
        /** @var Collection<string, Collection<int, QuestionAnswer>> $grouped */
        $grouped = QuestionAnswer::where('user_id', $userId)
            ->whereIn('matchday_question_id', MatchdayQuestion::where('matchday_id', $matchday->id)->select('id'))
            ->get()
            ->groupBy('score_set')
            ->map(fn (Collection $answers) => $answers->keyBy('matchday_question_id'));

        return $grouped;
    }

    /**
     * Trafność pytań z banku we wcześniejszych kolejkach (09.12.2026, panel pytań): id szablonu => odsetek poprawnych
     * odpowiedzi graczy (null bez odpowiedzi), liczba odpowiedzi i w ilu rozstrzygniętych pytaniach szablon był
     * (każdy zestaw osobno). Liczą się tylko pytania rozstrzygnięte Tak / Nie (bez unieważnionych). 10 minut w pamięci.
     *
     * @return array<int, array{right: ?int, answers: int, used: int}>
     */
    public static function templateAccuracy(): array
    {
        return cache()->remember('questions.template-accuracy', 600, function (): array {
            $answers = QuestionAnswer::query()
                ->join('matchday_questions as mq', 'mq.id', '=', 'question_answers.matchday_question_id')
                ->whereNotNull('mq.question_template_id')
                ->whereNotNull('mq.correct')
                ->where('mq.voided', false)
                ->selectRaw('mq.question_template_id as template, COUNT(*) as total, SUM(CASE WHEN question_answers.answer = mq.correct THEN 1 ELSE 0 END) as hits')
                ->groupBy('mq.question_template_id')
                ->toBase()
                ->get()
                ->keyBy('template');
            $used = MatchdayQuestion::query()
                ->whereNotNull('question_template_id')
                ->whereNotNull('correct')
                ->where('voided', false)
                ->selectRaw('question_template_id as template, COUNT(*) as used')
                ->groupBy('question_template_id')
                ->toBase()
                ->get();

            $out = [];
            foreach ($used as $row) {
                $hit = $answers->get($row->template);
                $total = (int) ($hit->total ?? 0);
                $out[(int) $row->template] = [
                    'right' => $total > 0 ? (int) round((int) $hit->hits * 100 / $total) : null,
                    'answers' => $total,
                    'used' => (int) $row->used,
                ];
            }

            return $out;
        });
    }

    /**
     * Jak odpowiadali kibice: id pytania => odsetek odpowiedzi TAK (null, gdy nikt nie odpowiedział) i liczba odpowiedzi.
     *
     * @param  iterable<int, int>  $questionIds
     * @return array<int, array{yes: ?int, answers: int}>
     */
    public static function crowd(iterable $questionIds): array
    {
        $ids = collect($questionIds)->values();
        $counts = $ids->isEmpty() ? collect() : QuestionAnswer::whereIn('matchday_question_id', $ids)
            ->selectRaw('matchday_question_id, COUNT(*) as total, SUM(CASE WHEN answer THEN 1 ELSE 0 END) as yes')
            ->groupBy('matchday_question_id')
            ->toBase()
            ->get()
            ->keyBy('matchday_question_id');

        $crowd = [];
        foreach ($ids as $id) {
            $row = $counts->get($id);
            $total = (int) ($row->total ?? 0);
            $crowd[(int) $id] = ['yes' => $total > 0 ? (int) round((int) $row->yes * 100 / $total) : null, 'answers' => $total];
        }

        return $crowd;
    }

    /**
     * Krótkie podsumowanie odpowiedzi gracza w jednym zestawie.
     *
     * @param  Collection<int, QuestionAnswer>  $answers
     * @return array{answered: int, attack: int, defense: int}
     */
    public static function summary(Collection $answers): array
    {
        return [
            'answered' => $answers->count(),
            'attack' => $answers->where('side', 'attack')->count(),
            'defense' => $answers->where('side', 'defense')->count(),
        ];
    }

    /**
     * Gracz odpowiada (true/false) albo pomija pytanie (null). Strona bonusu zostaje, jeśli już była.
     *
     * @throws DomainException
     */
    public static function answer(User $user, MatchdayQuestion $question, ?bool $answer): void
    {
        self::ensureOpen($question);

        if ($answer === null) {
            QuestionAnswer::where('matchday_question_id', $question->id)->where('user_id', $user->id)->delete();

            return;
        }

        QuestionAnswer::updateOrCreate(
            ['matchday_question_id' => $question->id, 'user_id' => $user->id, 'score_set' => $question->score_set],
            ['answer' => $answer],
        );
    }

    /**
     * Strona bonusu pytania: attack (OF) albo defense (DEF). Działa tylko dla pytania, na które gracz odpowiedział.
     *
     * @throws DomainException
     */
    public static function side(User $user, MatchdayQuestion $question, string $side): void
    {
        self::ensureOpen($question);

        if (! in_array($side, QuestionAnswer::SIDES, true)) {
            throw new DomainException(__('Unknown bonus side.'));
        }

        QuestionAnswer::where('matchday_question_id', $question->id)->where('user_id', $user->id)->update(['side' => $side]);
    }

    /**
     * Prawidłowa odpowiedź pytania (panel pytań i protokół meczu na żywo): 'yes', 'no', 'void' albo '' (jeszcze nie wiadomo).
     * Każda zmiana odświeża kolejkę na żywo (LiveScore::touch).
     */
    public static function settle(MatchdayQuestion $question, string $value): void
    {
        $old = ['correct' => $question->correct, 'voided' => $question->voided];
        cache()->forget('questions.template-accuracy');
        $question->update([
            'correct' => match ($value) {
                'yes' => true,
                'no' => false,
                default => null,
            },
            'voided' => $value === 'void',
        ]);
        Audit::log('questions.settled', null, $old, ['correct' => $question->correct, 'voided' => $question->voided], $question->text);
        LiveScore::touch($question->matchday_id);
    }

    /**
     * Bonus z pytań osobno dla ataku i obrony: trafienia danej strony, a przy choćby jednym pudle tej strony zero.
     * Pudło w pytaniu ataku nie rusza obrony i odwrotnie. Pytania bez wpisanej odpowiedzi admina na razie się nie liczą.
     *
     * @param  Collection<int, MatchdayQuestion>  $questions
     * @param  Collection<int, QuestionAnswer>  $answers  id pytania => odpowiedź gracza
     *                                                    attack_open / defense_open: odpowiedzi gracza na pytania jeszcze bez rozstrzygnięcia (podgląd na żywo, LiveScore).
     * @return array{attack: int, defense: int, attack_missed: bool, defense_missed: bool, attack_open: int, defense_open: int}
     */
    public static function bonus(Collection $questions, Collection $answers): array
    {
        $hits = ['attack' => 0, 'defense' => 0];
        $missed = ['attack' => false, 'defense' => false];
        $open = ['attack' => 0, 'defense' => 0];

        foreach ($questions as $question) {
            $answer = $answers->get($question->id);

            if ($answer === null || $question->voided) {
                continue;
            }

            $side = $answer->side === 'defense' ? 'defense' : 'attack';

            if ($question->correct === null) {
                $open[$side]++;

                continue;
            }

            if ($answer->answer !== $question->correct) {
                $missed[$side] = true;
            } else {
                $hits[$side]++;
            }
        }

        return [
            'attack' => $missed['attack'] ? 0 : $hits['attack'],
            'defense' => $missed['defense'] ? 0 : $hits['defense'],
            'attack_missed' => $missed['attack'],
            'defense_missed' => $missed['defense'],
            'attack_open' => $open['attack'],
            'defense_open' => $open['defense'],
        ];
    }

    /**
     * Bonusy z pytań wszystkich graczy kolejki naraz (rozliczenie): user_id => typ rozgrywek => bonus z jego zestawu.
     *
     * @return array<int, array<int|string, array{attack: int, defense: int, attack_missed: bool, defense_missed: bool, attack_open: int, defense_open: int}>>
     */
    public static function bonusesFor(Matchday $matchday): array
    {
        $questions = self::for($matchday);

        if ($questions->isEmpty()) {
            return [];
        }

        $bySet = $questions->groupBy('score_set');

        /** @var array<int, array<int|string, array{attack: int, defense: int, attack_missed: bool, defense_missed: bool, attack_open: int, defense_open: int}>> $out */
        $out = [];
        foreach (QuestionAnswer::whereIn('matchday_question_id', $questions->pluck('id'))->get()->groupBy(['user_id', 'score_set']) as $userId => $answersBySet) {
            foreach ($answersBySet as $set => $answers) {
                $out[(int) $userId][(string) $set] = self::bonus($bySet->get($set, collect()), $answers->keyBy('matchday_question_id'));
            }
        }

        return $out;
    }

    /**
     * Admin układa zestaw pytań jednego typu rozgrywek z banku (lista id szablonów w kolejności, najwyżej PER_SET).
     * Pytania z banku użyte już w innym zestawie tej kolejki są pomijane. Pytania, na które ktoś już odpowiedział,
     * zostają, jeśli są dalej na liście.
     *
     * @param  list<int>  $templateIds
     *
     * @throws DomainException
     */
    public static function setForMatchday(Matchday $matchday, string $set, array $templateIds): void
    {
        self::ensureSet($set);

        $usedElsewhere = MatchdayQuestion::where('matchday_id', $matchday->id)->where('score_set', '!=', $set)
            ->whereNotNull('question_template_id')->pluck('question_template_id')->map(fn ($id) => (int) $id)->all();
        $templateIds = array_values(array_diff(array_unique($templateIds), $usedElsewhere));
        $templateIds = array_slice($templateIds, 0, self::PER_SET);
        $templates = QuestionTemplate::whereIn('id', $templateIds)->get()->keyBy('id');

        DB::transaction(function () use ($matchday, $set, $templateIds, $templates) {
            $inSet = fn () => MatchdayQuestion::where('matchday_id', $matchday->id)->where('score_set', $set);
            $existing = $inSet()->get()->keyBy('question_template_id');

            // Usuwamy pytania spoza nowej listy, a pozostałe chwilowo przesuwamy, żeby nie zderzyć się z unikalną pozycją.
            $inSet()->whereNotIn('question_template_id', $templateIds)->delete();
            $inSet()->update(['position' => DB::raw('position + 100')]);

            foreach ($templateIds as $index => $templateId) {
                $template = $templates->get($templateId);
                if (! $template) {
                    continue;
                }

                if ($question = $existing->get($templateId)) {
                    // Zapytaniem, nie modelem: model pamięta pozycję sprzed przesunięcia o 100, więc przy tej samej
                    // pozycji uznałby, że nic się nie zmieniło, i pytanie zostałoby z numerem 101, 102 … (28.12.2026).
                    MatchdayQuestion::whereKey($question->id)->update(['position' => $index + 1]);
                } else {
                    MatchdayQuestion::create([
                        'matchday_id' => $matchday->id,
                        'score_set' => $set,
                        'question_template_id' => $template->id,
                        'position' => $index + 1,
                        'text' => $template->text,
                    ]);
                    $template->increment('times_used');
                }
            }

            self::renumber($matchday, $set);
        });
    }

    /** Numeracja zestawu od 1 po kolei (np. pytanie spoza banku zostałoby po przesunięciu na pozycji 100+). */
    public static function renumber(Matchday $matchday, string $set): void
    {
        $rows = MatchdayQuestion::where('matchday_id', $matchday->id)->where('score_set', $set)
            ->orderBy('position')->get(['id', 'position']);

        foreach ($rows->values() as $index => $row) {
            if ((int) $row->position !== $index + 1) {
                MatchdayQuestion::whereKey($row->id)->update(['position' => $index + 1]);
            }
        }
    }

    /** Od tylu odpowiedzi procent trafnych uznajemy za wiarygodny (dobór najtrudniejszych do Ligi Legend). */
    public const RELIABLE_ANSWERS = 20;

    /** Klucz w club_settings: '0' wyłącza automatyczny dobór pytań po dodaniu meczu do kolejki. */
    public const AUTO_SETTING = 'questions_autofill';

    /** Czy nowy mecz w kolejce dostaje pytania automatycznie (domyślnie tak). */
    public static function autoEnabled(): bool
    {
        try {
            return DB::table('club_settings')->where('key', self::AUTO_SETTING)->value('value') !== '0';
        } catch (\Throwable) {
            return true;
        }
    }

    public static function setAutoEnabled(bool $enabled): void
    {
        DB::table('club_settings')->upsert([['key' => self::AUTO_SETTING, 'value' => $enabled ? '1' : '0', 'created_at' => now(), 'updated_at' => now()]], ['key'], ['value', 'updated_at']);
    }

    /**
     * Dobór pytań dla nowego meczu w kolejce (28.12.2026, zamiast losowania): każdy pusty zestaw dostaje pytania
     * najczęściej używane w meczach tej samej grupy rozgrywek (copyGroup: liga, Puchar Polski, sparing, puchary
     * europejskie), najpierw te z tego samego zestawu. Liga Legend dostaje z tej puli najtrudniejsze: najniższy procent
     * trafnych przy co najmniej RELIABLE_ANSWERS odpowiedziach (dobierana pierwsza, żeby inne zestawy ich nie zabrały).
     * Liczą się tylko kolejki opublikowane albo rozegrane, z meczem: szkice i losowe pytania pustych kolejek nie.
     * Za mało historii: miejsca zostają puste. Zestawy, które mają już pytania, zostają bez zmian. Zwraca liczbę dodanych.
     */
    public static function suggestFill(Matchday $matchday): int
    {
        $group = self::copyGroup($matchday->competition);
        $history = MatchdayQuestion::query()
            ->join('matchdays as md', 'md.id', '=', 'matchday_questions.matchday_id')
            ->where('md.id', '!=', $matchday->id)
            ->whereNotNull('md.opponent')->whereNotNull('md.kickoff_at')
            ->where(fn ($q) => $q->where('md.is_draft', false)->orWhere('md.status', MatchdayStatus::Played->value))
            ->whereNotNull('matchday_questions.question_template_id')
            ->toBase()
            ->get(['matchday_questions.question_template_id as template', 'matchday_questions.score_set as score_set', 'md.competition as competition'])
            ->filter(fn ($row) => self::copyGroup($row->competition) === $group);

        if ($history->isEmpty()) {
            return 0;
        }

        $active = QuestionTemplate::where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $accuracy = self::templateAccuracy();
        $all = self::for($matchday);
        $taken = $all->pluck('question_template_id')->filter()->map(fn ($id) => (int) $id)->flip()->all();
        $sets = self::sets();
        $legends = CompetitionType::Legends->value;
        usort($sets, fn ($a, $b) => ($b === $legends) <=> ($a === $legends));
        $added = 0;

        foreach ($sets as $set) {
            if ($all->where('score_set', $set)->isNotEmpty()) {
                continue;
            }

            /** @var array<int, array{same: int, total: int}> $stats */
            $stats = [];
            foreach ($history as $row) {
                $id = (int) $row->template;
                if (! $active->has($id) || isset($taken[$id])) {
                    continue;
                }
                $stats[$id] ??= ['same' => 0, 'total' => 0];
                $stats[$id]['total']++;
                if ($row->score_set === $set) {
                    $stats[$id]['same']++;
                }
            }

            $rank = function (int $id) use ($stats, $set, $legends, $accuracy): array {
                $often = [-$stats[$id]['same'], -$stats[$id]['total'], $id];
                if ($set !== $legends) {
                    return $often;
                }
                $right = $accuracy[$id]['right'] ?? null;
                $reliable = $right !== null && ($accuracy[$id]['answers'] ?? 0) >= self::RELIABLE_ANSWERS;

                return [$reliable ? 0 : 1, $reliable ? $right : 0, ...$often];
            };
            $ids = array_keys($stats);
            usort($ids, fn ($a, $b) => $rank($a) <=> $rank($b));
            $picked = array_slice($ids, 0, self::PER_SET);

            if ($picked !== []) {
                self::setForMatchday($matchday, $set, $picked);
                foreach ($picked as $id) {
                    $taken[$id] = true;
                }
                $added += count($picked);
            }
        }

        return $added;
    }

    /**
     * Grupa meczów do kopiowania pytań: liga, Puchar Polski, sparing albo puchary europejskie (LM, LE i LK razem).
     * Kolejka bez wpisanych rozgrywek liczy się jak liga, a dowolny starszy tekst jest grupą sam dla siebie.
     */
    public static function copyGroup(?string $competition): string
    {
        return match ($competition) {
            null, '' => MatchCompetition::League->value,
            MatchCompetition::ChampionsLeague->value, MatchCompetition::EuropaLeague->value, MatchCompetition::ConferenceLeague->value => 'european',
            default => $competition,
        };
    }

    /**
     * Kolejka do skopiowania pytań (28.12.2026): ostatni wcześniejszy mecz tej samej grupy rozgrywek (copyGroup),
     * który ma jakiekolwiek pytania, także z poprzednich sezonów i także jeszcze nierozegrany (szkic).
     * „Wcześniejszy” po terminie meczu; bez terminu decyduje sezon i numer kolejki.
     */
    public static function copySource(Matchday $matchday): ?Matchday
    {
        $group = self::copyGroup($matchday->competition);
        $seasonNumbers = Season::pluck('number', 'id');
        $key = fn (Matchday $m) => [$m->kickoff_at?->getTimestamp() ?? PHP_INT_MAX, (int) ($seasonNumbers[$m->season_id] ?? 0), (int) $m->number];
        $target = $key($matchday);

        return Matchday::whereKeyNot($matchday->id)
            ->whereIn('id', MatchdayQuestion::select('matchday_id'))
            ->get()
            ->filter(fn (Matchday $m) => self::copyGroup($m->competition) === $group && ($key($m) <=> $target) < 0)
            ->sort(fn (Matchday $a, Matchday $b) => $key($b) <=> $key($a))
            ->first();
    }

    /**
     * Kopiuje pytania ze wszystkich zestawów kolejki źródłowej (te same pytania z banku, w tej samej kolejności).
     * Zestawy, w których ktoś już odpowiedział albo pytanie jest rozstrzygnięte, zostają bez zmian, tak samo
     * zestawy puste w źródle. Pytania spoza banku nie są kopiowane.
     *
     * @return array{copied: list<string>, locked: list<string>}
     */
    public static function copyFrom(Matchday $target, Matchday $source): array
    {
        $sourceQuestions = self::for($source);
        $targetQuestions = MatchdayQuestion::where('matchday_id', $target->id)->withCount('answers')->get();
        $copied = [];
        $locked = [];

        DB::transaction(function () use ($target, $sourceQuestions, $targetQuestions, &$copied, &$locked) {
            /** @var array<string, list<int>> $plan */
            $plan = [];
            foreach (self::sets() as $set) {
                $ids = $sourceQuestions->where('score_set', $set)->pluck('question_template_id')->filter()
                    ->map(fn ($id) => (int) $id)->values()->all();
                if ($ids === []) {
                    continue;
                }
                $current = $targetQuestions->where('score_set', $set);
                if ($current->contains(fn ($q) => $q->answers_count > 0 || $q->voided || $q->correct !== null)) {
                    $locked[] = $set;

                    continue;
                }
                $plan[$set] = $ids;
            }

            // Najpierw czyścimy zastępowane zestawy, żeby pytanie przechodzące z jednego zestawu do innego
            // nie zostało odrzucone jako „już użyte w innym zestawie tej kolejki”.
            foreach (array_keys($plan) as $set) {
                self::setForMatchday($target, $set, []);
            }
            foreach ($plan as $set => $ids) {
                self::setForMatchday($target, $set, array_values($ids));
                $copied[] = $set;
            }
        });

        return ['copied' => $copied, 'locked' => $locked];
    }

    /**
     * Automat: uzupełnia zestaw kolejki do PER_SET pytań z aktywnego banku. Z jednej kategorii bierze najwyżej jedno pytanie
     * (licząc też te, które już są w zestawie), pomija pytania z innych zestawów tej kolejki, a najpierw sięga po najrzadziej
     * używane (przy remisie losowo). Pytania bez kategorii nie blokują się nawzajem. Zwraca liczbę dodanych pytań.
     */
    public static function autoFill(Matchday $matchday, string $set): int
    {
        self::ensureSet($set);

        $all = self::for($matchday);
        $current = $all->where('score_set', $set)->pluck('question_template_id')->filter()->map(fn ($id) => (int) $id)->values()->all();
        $taken = $all->pluck('question_template_id')->filter()->map(fn ($id) => (int) $id)->all();
        $free = self::PER_SET - count($current);

        if ($free <= 0) {
            return 0;
        }

        $usedCategories = QuestionTemplate::whereIn('id', $current)->whereNotNull('category')->pluck('category')
            ->map(fn ($c) => mb_strtolower($c))->all();

        $picked = [];
        foreach (QuestionTemplate::where('is_active', true)->whereNotIn('id', $taken)->get()
            ->shuffle()->sortBy('times_used') as $template) {
            $category = $template->category ? mb_strtolower($template->category) : null;
            if ($category !== null && in_array($category, $usedCategories, true)) {
                continue;
            }

            $picked[] = $template->id;
            if ($category !== null) {
                $usedCategories[] = $category;
            }
            if (count($picked) === $free) {
                break;
            }
        }

        if ($picked !== []) {
            self::setForMatchday($matchday, $set, [...$current, ...$picked]);
        }

        return count($picked);
    }

    /** @throws DomainException */
    private static function ensureSet(string $set): void
    {
        if (! in_array($set, self::sets(), true)) {
            throw new DomainException(__('Unknown competition type.'));
        }
    }

    /** @throws DomainException */
    /**
     * Cofnięcie odpowiedzi (22.12.2026, przycisk „Pytania” w asystencie typowania): gracz kasuje swoje odpowiedzi
     * na pytania bonusowe kolejki, wszystkie albo tylko w jednym typie rozgrywek. Tylko do gwizdka.
     * Zwraca skasowane (id pytania => odpowiedź i strona), żeby można je było przywrócić (restoreAnswers).
     *
     * @return array<int, array{answer: bool, side: ?string}>
     *
     * @throws DomainException
     */
    public static function recallAnswers(User $user, Matchday $matchday, ?string $set = null): array
    {
        if (! $matchday->isOpenForTips()) {
            throw new DomainException(__('Tipping for this matchday is closed.'));
        }

        $query = QuestionAnswer::where('user_id', $user->id)
            ->whereIn('matchday_question_id', MatchdayQuestion::where('matchday_id', $matchday->id)->select('id'))
            ->when($set !== null, fn ($q) => $q->where('score_set', $set));

        $removed = [];
        foreach ($query->clone()->get() as $answer) {
            $removed[(int) $answer->matchday_question_id] = ['answer' => (bool) $answer->answer, 'side' => $answer->side];
        }

        $query->delete();

        return $removed;
    }

    /**
     * Przywraca odpowiedzi skasowane przez recallAnswers (tylko na pytania wciąż bez odpowiedzi). Zwraca, ile wróciło.
     *
     * @param  array<int, array{answer: bool, side: ?string}>  $answers
     */
    public static function restoreAnswers(User $user, Matchday $matchday, array $answers): int
    {
        $questions = MatchdayQuestion::where('matchday_id', $matchday->id)->whereIn('id', array_keys($answers))->get()->keyBy('id');
        $mine = QuestionAnswer::where('user_id', $user->id)->whereIn('matchday_question_id', $questions->keys())->pluck('matchday_question_id')->all();
        $restored = 0;

        foreach ($answers as $questionId => $previous) {
            $question = $questions->get((int) $questionId);
            if (! $question || in_array($question->id, $mine)) {
                continue;
            }

            try {
                self::answer($user, $question, (bool) $previous['answer']);
                if (in_array($previous['side'] ?? null, QuestionAnswer::SIDES, true)) {
                    self::side($user, $question, $previous['side']);
                }
                $restored++;
            } catch (DomainException) {
                // Typowanie zamknięte: odpowiedź zostaje skasowana.
            }
        }

        return $restored;
    }

    private static function ensureOpen(MatchdayQuestion $question): void
    {
        if (! $question->matchday?->isOpenForTips()) {
            throw new DomainException(__('Tipping for this matchday is closed.'));
        }
    }
}
