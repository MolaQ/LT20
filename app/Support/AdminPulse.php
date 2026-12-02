<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Models\LechMatch;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\PageView;
use App\Models\Season;
use App\Models\Tip;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Liczby pulpitu panelu (2.12.2026): tydzień do tygodnia z ostatnich 4 tygodni, krzywa typów kolejki na żywo
 * i kroki dnia meczowego. Tygodnie to okna 7 dni liczone wstecz od teraz (ostatni = 7 dni do teraz).
 */
final class AdminPulse
{
    public const WEEKS = 4;

    /** Krzywa typów: ile godzin przed pierwszym gwizdkiem (albo przed teraz) pokazujemy. */
    public const CURVE_HOURS = 48;

    /**
     * Wskaźniki tydzień do tygodnia: wartości od najstarszego tygodnia do bieżącego.
     * Aktywni gracze = różni gracze, którzy zapisali typ w tygodniu; odwiedziny = różni odwiedzający (page_views).
     *
     * @return array<string, list<int>>
     */
    public static function weeks(): array
    {
        /** @var array<string, list<int>> */
        return Cache::remember('admin:pulse:weeks', 300, function () {
            $series = ['players' => [], 'tips' => [], 'visits' => [], 'accounts' => []];
            for ($i = self::WEEKS - 1; $i >= 0; $i--) {
                $to = now()->subDays(7 * $i);
                $from = $to->copy()->subDays(7);
                $series['players'][] = Tip::whereBetween('saved_at', [$from, $to])->distinct()->count('user_id');
                $series['tips'][] = Tip::whereBetween('saved_at', [$from, $to])->count();
                $series['visits'][] = PageView::whereBetween('created_at', [$from, $to])->distinct()->count('visitor_hash');
                $series['accounts'][] = User::whereBetween('created_at', [$from, $to])->count();
            }

            return $series;
        });
    }

    /**
     * Zmiana bieżącego tygodnia względem poprzedniego w procentach (null, gdy poprzedni był zerowy).
     *
     * @param  list<int>  $values
     */
    public static function change(array $values): ?int
    {
        $now = (int) end($values);
        $before = (int) ($values[count($values) - 2] ?? 0);

        return $before > 0 ? (int) round(($now - $before) * 100 / $before) : null;
    }

    /**
     * Narastająca liczba typów kolejki co godzinę w ostatnich CURVE_HOURS godzinach przed gwizdkiem (albo przed teraz).
     *
     * @return array{points: list<int>, from: CarbonInterface, to: CarbonInterface, total: int}
     */
    public static function tipsCurve(Matchday $matchday): array
    {
        $to = $matchday->kickoff_at !== null && $matchday->kickoff_at->lt(now()) ? $matchday->kickoff_at->copy() : now();
        $from = $to->copy()->subHours(self::CURVE_HOURS);

        /** @var array{points: list<int>, total: int} $data */
        $data = Cache::remember('admin:pulse:curve:'.$matchday->id, 15, function () use ($matchday, $from, $to) {
            $times = Tip::where('matchday_id', $matchday->id)->where('saved_at', '<=', $to)
                ->pluck('saved_at')->map(fn ($at) => Carbon::parse($at)->getTimestamp())->sort()->values();
            $points = [];
            for ($h = 0; $h <= self::CURVE_HOURS; $h++) {
                $edge = $from->copy()->addHours($h)->getTimestamp();
                $points[] = $times->filter(fn (int $t) => $t <= $edge)->count();
            }

            return ['points' => $points, 'total' => $times->count()];
        });

        return [...$data, 'from' => $from, 'to' => $to];
    }

    /**
     * Kroki dnia meczowego kolejki: mecz, pytania, publikacja, typowanie, skład Lecha, wynik, rozliczenie.
     * Stan: 'done', 'now' (pierwszy niezrobiony albo trwające typowanie) albo 'todo'.
     *
     * @return list<array{key: string, label: string, note: string, state: string, route: string, params: array<string, int|string>}>
     */
    public static function steps(Matchday $matchday): array
    {
        $lech = $matchday->lechMatch;
        $questions = MatchdayQuestion::where('matchday_id', $matchday->id)->count();
        $live = HomeStats::live($matchday);
        $kicked = $matchday->kickoff_at !== null && $matchday->kickoff_at->lte(now());
        $played = $matchday->status === MatchdayStatus::Played;
        $lineup = $lech instanceof LechMatch && $lech->appearances()->exists();
        $result = $lech instanceof LechMatch && $lech->lech_goals !== null;
        $season = $matchday->season;
        // Wynik, skład i protokół kolejki wpisuje się w panelu wyników.
        $report = ['season' => $matchday->season_id, 'matchday' => $matchday->number];
        $md = ['sezon' => $season instanceof Season ? $season->number : 0, 'kolejka' => $matchday->number];

        $steps = [
            ['match', __('Match'), $matchday->isFilled() ? (string) $matchday->kickoff_at?->translatedFormat('D H:i') : __('No rival or date'), $matchday->isFilled(), 'dashboard.matchdays', []],
            ['questions', __('Questions'), trans_choice(':count question|:count questions', $questions, ['count' => $questions]), $questions >= Questions::PER_SET, 'dashboard.questions', $md],
            ['publish', __('Publication'), $matchday->is_draft ? __('Draft') : __('Published'), ! $matchday->is_draft, 'dashboard.matchdays', []],
            ['tips', __('Tipping'), $live['tips'].' / '.$live['players'], $kicked || $played, 'dashboard.tips-overview', []],
            ['lineup', __('Lech lineup'), $lineup ? __('Entered') : __('An hour before the match'), $lineup || $played, 'dashboard.results', $report],
            ['result', __('Result and match report'), $result ? $lech->lech_goals.':'.$lech->opponent_goals : __('After the match'), $result || $played, 'dashboard.results', $report],
            ['settle', __('Settlement'), $played ? __('Done') : __('After the match report'), $played, 'dashboard.results', $report],
        ];

        $current = false;

        return array_values(array_map(function (array $s) use (&$current, $matchday) {
            [$key, $label, $note, $done, $route, $params] = $s;
            $state = $done ? 'done' : 'todo';
            if ($key === 'tips' && ! $done && $matchday->isOpenForTips()) {
                $state = 'now';
            } elseif (! $done && ! $current) {
                $state = 'now';
            }
            if (! $done) {
                $current = true;
            }

            return ['key' => $key, 'label' => (string) $label, 'note' => (string) $note, 'state' => $state, 'route' => $route, 'params' => $params];
        }, $steps));
    }
}
