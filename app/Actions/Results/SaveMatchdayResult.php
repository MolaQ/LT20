<?php

namespace App\Actions\Results;

use App\Actions\Competitions\DrawNextSwissRound;
use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Support\Audit;
use App\Support\LegendsLeague;
use App\Support\MatchReport;
use App\Support\Push;
use App\Support\RecalcSteps;
use App\Support\SystemFeed;
use App\Support\TipRules;
use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Admin wpisuje wynik meczu Lecha (po 90 minutach, Lech : rywal, regulamin, punkt 11). Wynik zapisuje się
 * od razu (saveScore), a przeliczenie
 * (recalculate) ustawia kolejkę na „rozegrana” i liczy punkty. Kolejka już przeliczona przelicza się
 * od nowa po każdej zmianie (robi to strona wyników).
 *
 * Zasady:
 *  - tylko w aktywnym sezonie, po godzinie meczu, dla kolejki nieprzełożonej,
 *  - kolejki po kolei: poprzednia musi mieć wynik (puchar potrzebuje zwycięzców poprzedniej rundy),
 *  - poprawka jest możliwa, dopóki następna kolejka nie ma wyniku.
 */
class SaveMatchdayResult
{
    public function __construct(private ScoreMatchday $score) {}

    /**
     * Zapis wyniku z przeliczeniem.
     *
     * @return array{teams: int, fixtures: int, eliminated: int}
     *
     * @throws DomainException
     */
    public function handle(Matchday $matchday, mixed $lechGoals, mixed $opponentGoals): array
    {
        $this->saveScore($matchday, $lechGoals, $opponentGoals);

        return $this->recalculate($matchday->fresh());
    }

    /**
     * Wynik meczu (bez przeliczenia).
     *
     * @throws DomainException
     */
    public function saveScore(Matchday $matchday, mixed $lechGoals, mixed $opponentGoals): void
    {
        self::ensureEditable($matchday);

        $lech = TipRules::goals($lechGoals);
        $opponent = TipRules::goals($opponentGoals);

        if ($lech === null || $opponent === null) {
            throw new DomainException(__('Enter the score as numbers from 0 to :max.', ['max' => TipRules::MAX_GOALS]));
        }

        if ($matchday->lech_goals === $lech && $matchday->opponent_goals === $opponent) {
            return;
        }

        $old = $matchday->scoreLine();
        $matchday->update(['lech_goals' => $lech, 'opponent_goals' => $opponent]);

        // Raport meczu Lecha trzyma kopię wyniku (czyste konta liczą się od straconych goli).
        if ($match = $matchday->lechMatch) {
            $match->update(['lech_goals' => $lech, 'opponent_goals' => $opponent]);
            MatchReport::store($match);
        }

        Audit::log('matchday.result', null, ['result' => $old], ['result' => $matchday->orderScore($lech, $opponent)], $this->label($matchday));
    }

    /**
     * Przeliczenie kolejki: status „rozegrana”, punkty i mecze.
     *
     * $progress (opcjonalnie): fn(int $procent, string $etap) do paska postępu przy przeliczeniu w tle (Jobs\RecalculateMatchday).
     * $finish = false: bez kroków po rozliczeniu (Hall of Fame, statystyki, odznaki, kontrola), robi je Jobs\FinishMatchday.
     *
     * @return array{teams: int, fixtures: int, eliminated: int, swiss: int}
     *
     * @throws DomainException
     */
    public function recalculate(Matchday $matchday, ?Closure $progress = null, bool $finish = true): array
    {
        $progress ??= fn (int $percent, string $label) => null;

        self::ensureEditable($matchday);

        if ($matchday->lech_goals === null || $matchday->opponent_goals === null) {
            throw new DomainException(__('Enter the result of the Lech match first.'));
        }

        $wasPlayed = $matchday->status === MatchdayStatus::Played;

        // Do trzech prób: zakleszczenie bazy (np. gracz zapisuje coś w tej samej chwili) cofa całość i liczy od nowa.
        // Kolejka z bazy w każdej próbie, bo po cofnięciu model w pamięci miałby już status „rozegrana”.
        $stats = DB::transaction(function () use ($matchday, $progress, $wasPlayed): array {
            Matchday::findOrFail($matchday->id)->update(['status' => MatchdayStatus::Played]);
            // Lista kroków po rozliczeniu zapisuje się razem z punktami, więc po awarii wiadomo, co dokończyć.
            RecalcSteps::open($matchday->id);

            $progress(15, __('Scoring teams and matches'));
            $stats = $this->score->handle($matchday->fresh());
            $progress(70, __('Drawing next rounds'));

            // Liga podwórkowa: pary kolejnej rundy losujemy od razu według nowej klasyfikacji.
            $stats['swiss'] = app(DrawNextSwissRound::class)->afterMatchday($matchday->fresh());
            // Liga Legend: pary następnej kolejki według nowej tabeli, bez zespołów, które właśnie odpadły.
            LegendsLeague::drawNext($matchday->fresh());

            // Informacje systemowe: wynik kolejki i nowe pary Ligi podwórkowej (tylko przy pierwszym przeliczeniu).
            if (! $wasPlayed && $stats['swiss'] > 0) {
                SystemFeed::record('competitions', 'Liga podwórkowa: pairs for round :round drawn', ['round' => $matchday->number + 1], 'results', ['c' => 'swiss', 'round' => $matchday->number + 1]);
            }
            if (! $wasPlayed) {
                $md = $matchday->fresh();
                SystemFeed::record(
                    'results',
                    'Matchday :number settled: :fixture :score',
                    ['number' => $md->number, 'fixture' => $md->fixture, 'score' => $md->scoreLine()],
                    'results',
                    ['round' => $md->number],
                );
            }

            Audit::log(
                'matchday.scored',
                null,
                ['status' => $wasPlayed ? MatchdayStatus::Played->value : 'pending'],
                ['result' => $matchday->scoreLine(), 'matches' => $stats['fixtures']],
                $this->label($matchday),
            );

            return $stats;
        }, 3);
        $matchday->refresh();

        // Pierwsze przeliczenie: wynik i punkty na telefony graczy (po zapisie w bazie, w kolejce zadań).
        if (! $wasPlayed) {
            Push::results($matchday);
        }

        // Hall of Fame, Gwiazdy gry, statystyki, odznaki i kontrola poprawności: po zatwierdzeniu punktów, każdy krok osobno
        // (22.12.2026). Baza krócej trzyma blokady tabel, a błąd kroku nie cofa punktów i jest ponawiany (matchday:resume).
        if ($finish) {
            RecalcSteps::run($matchday->id, $progress);
        }

        return $stats;
    }

    private function label(Matchday $matchday): string
    {
        return __('Matchday :number', ['number' => $matchday->number]).' ('.$matchday->season->title.')';
    }

    /**
     * Czy można (jeszcze) wpisać wynik tej kolejki?
     * $lineup = true: tylko skład meczu (13.12.2026), który jest znany ok. godzinę przed meczem, więc wolno go wpisać
     * także przed gwizdkiem (wystarczy ustalona godzina meczu). Wynik, zdarzenia i przeliczenie dalej dopiero po gwizdku.
     *
     * @throws DomainException z powodem, gdy nie
     */
    public static function ensureEditable(Matchday $matchday, bool $lineup = false): void
    {
        if ($matchday->season?->status !== SeasonStatus::Active) {
            throw new DomainException(__('Results can be entered only in the active season.'));
        }

        if ($matchday->status === MatchdayStatus::Postponed) {
            throw new DomainException(__('The match is postponed. Set a new date or choose another match first.'));
        }

        if ($matchday->kickoff_at === null) {
            throw new DomainException(__('The result can be entered after the match starts.'));
        }

        if (! $lineup && now()->lt($matchday->kickoff_at)) {
            throw new DomainException(__('The result can be entered after the match starts.'));
        }

        $previous = Matchday::where('season_id', $matchday->season_id)->where('number', $matchday->number - 1)->first();

        if ($previous && $previous->status !== MatchdayStatus::Played) {
            throw new DomainException(__('Enter the result of the previous matchday first.'));
        }

        $nextPlayed = Matchday::where('season_id', $matchday->season_id)
            ->where('number', $matchday->number + 1)
            ->where('status', MatchdayStatus::Played)
            ->exists();

        if ($nextPlayed) {
            throw new DomainException(__('The next matchday already has a result, so this one cannot be changed.'));
        }
    }

    /** To samo co ensureEditable, ale jako tak/nie (do widoków). */
    public static function canEdit(Matchday $matchday, bool $lineup = false): bool
    {
        try {
            self::ensureEditable($matchday, $lineup);
        } catch (DomainException) {
            return false;
        }

        return true;
    }
}
