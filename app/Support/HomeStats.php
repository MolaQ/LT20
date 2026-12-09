<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Models\DesignatedPlayer;
use App\Models\Fixture;
use App\Models\HallOfFameAward;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\QuestionAnswer;
use App\Models\Season;
use App\Models\Tip;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Liczby na stronę główną (16.11.2026): puls bieżącej kolejki (odświeżany na żywo), ciekawostki sezonu
 * (celność typów, najskuteczniejsi) i liczby serwisu, które zmieniają się rzadko (na dole strony).
 * Liczymy tylko typy graczy (boty nie mają wierszy w tips).
 */
final class HomeStats
{
    /** Ile sekund puls kolejki jest wspólny dla wszystkich oglądających. */
    public const LIVE_TTL = 15;

    /**
     * Składy kolejki (30.11.2026): skład to gracz w jednych swoich rozgrywkach tej kolejki (np. 4 u gracza w lidze,
     * Pucharze Polski, pucharach europejskich i Lidze Legend). Liczymy tylko tych, którzy już typowali (automaty też);
     * skład jest ustawiony, gdy ma co najmniej jednego zawodnika.
     *
     * @param  Builder<Model>|null  $users  zapytanie z kolumną user_id zawężające graczy (panel)
     * @return array{set: int, total: int}
     */
    public static function squads(Matchday $matchday, ?Builder $users = null): array
    {
        $ids = Tip::where('matchday_id', $matchday->id)
            ->when($users, fn ($q) => $q->whereIn('user_id', $users))
            ->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->all();

        if ($ids === []) {
            return ['set' => 0, 'total' => 0];
        }

        $picked = DesignatedPlayer::where('matchday_id', $matchday->id)->whereIn('user_id', $ids)
            ->get(['user_id', 'score_set'])
            ->groupBy('user_id')
            ->map(fn (Collection $rows) => $rows->map(fn (DesignatedPlayer $row) => $row->score_set->value)->unique()->all());

        $set = 0;
        $total = 0;
        foreach ($ids as $id) {
            $types = array_map(fn ($type) => $type->value, PlayerCompetitions::types($id, $matchday->season_id, $matchday->number));
            $total += count($types);
            $set += count(array_intersect($types, $picked->get($id, [])));
        }

        return ['set' => $set, 'total' => $total];
    }

    /**
     * Puls kolejki: ile typów, składów, odpowiedzi i pojedynków, kto typował ostatnio (bez wyników typów).
     *
     * @return array{tips: int, players: int, percent: int, squads: int, squads_total: int, answers: int, duels: int, recent: array<int, string>}
     */
    public static function live(Matchday $matchday): array
    {
        // Wspólne dla wszystkich oglądających (puls odświeża się co 20 s u każdego): liczymy raz na 15 s.
        return Cache::remember('home:live:'.$matchday->id, self::LIVE_TTL, fn () => self::computeLive($matchday));
    }

    /** @return array{tips: int, players: int, percent: int, squads: int, squads_total: int, answers: int, duels: int, recent: array<int, string>} */
    private static function computeLive(Matchday $matchday): array
    {
        $tips = Tip::where('matchday_id', $matchday->id)->count();
        $players = Players::eligible()->count();
        $questionIds = MatchdayQuestion::where('matchday_id', $matchday->id)->pluck('id');

        return [
            'tips' => $tips,
            'players' => $players,
            'percent' => $players > 0 ? min(100, (int) round($tips * 100 / $players)) : 0,
            ...(fn (array $s) => ['squads' => $s['set'], 'squads_total' => $s['total']])(self::squads($matchday)),
            'answers' => $questionIds->isEmpty() ? 0 : QuestionAnswer::whereIn('matchday_question_id', $questionIds)->count(),
            'duels' => Fixture::where('round', $matchday->number)
                ->whereHas('competition', fn ($q) => $q->where('season_id', $matchday->season_id))->count(),
            // Ostatnio typujący (nazwy zespołów), od najświeższego.
            'recent' => Tip::where('matchday_id', $matchday->id)
                ->join('users', 'users.id', '=', 'tips.user_id')
                ->whereNotNull('users.team_name')
                ->orderByDesc('tips.saved_at')
                ->limit(6)
                ->pluck('users.team_name')
                ->all(),
        ];
    }

    /**
     * Ciekawostki sezonu z rozegranych kolejek: celność typów i najskuteczniejsi typerzy.
     *
     * @return array{matchdays: int, tips: int, outcome: int, exact: int, exact_count: int,
     *   top: array<int, array{team: string, user_id: int, tips: int, exact: int, outcome: int, percent: int}>}|null
     */
    public static function season(Season $season): ?array
    {
        // Zmienia się tylko po rozliczeniu kolejki (PageCache::flush).
        return PageCache::remember('home:season:'.$season->id, fn () => self::computeSeason($season));
    }

    /**
     * @return array{matchdays: int, tips: int, outcome: int, exact: int, exact_count: int,
     *   top: array<int, array{team: string, user_id: int, tips: int, exact: int, outcome: int, percent: int}>}|null
     */
    private static function computeSeason(Season $season): ?array
    {
        $played = Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Played->value)
            ->whereNotNull('lech_goals')->whereNotNull('opponent_goals')->get(['id', 'lech_goals', 'opponent_goals'])->keyBy('id');

        if ($played->isEmpty()) {
            return null;
        }

        $rows = Tip::whereIn('matchday_id', $played->keys())->get(['matchday_id', 'user_id', 'lech_goals', 'opponent_goals'])
            ->map(function (Tip $tip) use ($played) {
                $real = $played[$tip->matchday_id];

                return ['user_id' => $tip->user_id] + Scoring::tip($tip->lech_goals, $tip->opponent_goals, (int) $real->lech_goals, (int) $real->opponent_goals);
            });

        if ($rows->isEmpty()) {
            return null;
        }

        $byUser = $rows->groupBy('user_id')->map(fn ($tips, $userId) => [
            'user_id' => (int) $userId,
            'tips' => $tips->count(),
            'exact' => $tips->where('exact', true)->count(),
            'outcome' => $tips->where('outcome', true)->count(),
            'points' => $tips->sum('points'),
        ]);

        $top = $byUser->sortBy([['exact', 'desc'], ['outcome', 'desc'], ['points', 'desc'], ['user_id', 'asc']])->take(5)->values();
        $names = User::whereIn('id', $top->pluck('user_id'))->pluck('team_name', 'id');

        return [
            'matchdays' => $played->count(),
            'tips' => $rows->count(),
            'outcome' => (int) round($rows->where('outcome', true)->count() * 100 / $rows->count()),
            'exact' => (int) round($rows->where('exact', true)->count() * 100 / $rows->count()),
            'exact_count' => $rows->where('exact', true)->count(),
            'top' => $top->map(fn (array $row) => [
                'team' => (string) ($names[$row['user_id']] ?? '—'),
                'user_id' => $row['user_id'],
                'tips' => $row['tips'],
                'exact' => $row['exact'],
                'outcome' => $row['outcome'],
                'percent' => (int) round($row['outcome'] * 100 / max(1, $row['tips'])),
            ])->all(),
        ];
    }

    /**
     * Najskuteczniejsi typerzy: najwięcej trafionych rozstrzygnięć w procentach, przy remisie więcej typów.
     * Liczą się tylko gracze, którzy typowali co najmniej w połowie rozliczonych kolejek. Bez sezonu: cała historia.
     *
     * @return array{matchdays: int, min: int, rows: array<int, array{team: string, user_id: int, tips: int, outcome: int, percent: int}>}|null
     */
    public static function accuracy(?Season $season, int $limit = 5): ?array
    {
        $played = self::played($season);
        $rows = self::scoredTips($played);
        if ($rows->isEmpty()) {
            return null;
        }

        // Próg (09.12.2026): typ w co najmniej 3/4 rozegranych kolejek (wcześniej połowa: po 4 kolejkach 2 z 2 trafień
        // dawały 100% i pierwsze miejsce przed tymi, którzy typowali każdą kolejkę).
        $min = max(1, (int) ceil($played->count() * 3 / 4));
        $top = $rows->groupBy('user_id')
            ->map(fn ($tips, $userId) => [
                'user_id' => (int) $userId,
                'tips' => $tips->count(),
                'outcome' => $tips->where('outcome', true)->count(),
            ])
            ->filter(fn (array $row) => $row['tips'] >= $min)
            ->map(fn (array $row) => $row + ['percent' => (int) round($row['outcome'] * 100 / max(1, $row['tips']))])
            // Dokładny odsetek do sortowania, zaokrąglony tylko do wyświetlenia.
            ->sortBy([
                fn (array $a, array $b) => $b['outcome'] * $a['tips'] <=> $a['outcome'] * $b['tips'],
                ['tips', 'desc'],
                ['user_id', 'asc'],
            ])
            ->take($limit)->values();

        if ($top->isEmpty()) {
            return null;
        }
        $names = User::whereIn('id', $top->pluck('user_id'))->pluck('team_name', 'id');

        return [
            'matchdays' => $played->count(),
            'min' => $min,
            'rows' => $top->map(fn (array $row) => ['team' => (string) ($names[$row['user_id']] ?? '—')] + $row)->all(),
        ];
    }

    /**
     * Rotujące rankingi ciekawostek sezonu (strona główna): po pięć zespołów w każdym, puste rankingi pominięte.
     *
     * @return array<int, array{key: string, title: string, hint: string, rows: array<int, array{team: string, user_id: int, value: string, note: string}>}>
     */
    public static function boards(Season $season): array
    {
        // Tytuły rankingów są tłumaczone, więc pamięć osobno dla każdego języka.
        return PageCache::remember('home:boards:'.$season->id.':'.app()->getLocale(), fn () => self::computeBoards($season));
    }

    /** @return array<int, array{key: string, title: string, hint: string, rows: array<int, array{team: string, user_id: int, value: string, note: string}>}> */
    private static function computeBoards(Season $season): array
    {
        $played = self::played($season);
        if ($played->isEmpty()) {
            return [];
        }
        $tips = self::scoredTips($played);
        $order = $played->sortBy('number')->pluck('id')->values()->all();

        /** @var array<int, array{key: string, title: string, hint: string, list: array<int, array{user_id: int, value: string, note: string}>}> $boards */
        $boards = [];

        // Idealnie trafione wyniki.
        $boards[] = ['key' => 'exact', 'title' => __('Exact scores'), 'hint' => __('Most exact scores, then more right outcomes.'),
            'list' => $tips->groupBy('user_id')
                ->map(fn ($rows, $userId) => ['user_id' => (int) $userId, 'exact' => $rows->where('exact', true)->count(), 'outcome' => $rows->where('outcome', true)->count()])
                ->filter(fn (array $row) => $row['exact'] > 0)
                ->sortBy([['exact', 'desc'], ['outcome', 'desc'], ['user_id', 'asc']])->take(5)
                ->map(fn (array $row) => ['user_id' => $row['user_id'], 'value' => (string) $row['exact'], 'note' => trans_choice(':count right outcome|:count right outcomes', $row['outcome'])])
                ->values()->all()];

        // Trafione rozstrzygnięcia w procentach (typ co najmniej w połowie kolejek).
        $accuracy = self::accuracy($season);
        $boards[] = ['key' => 'outcome', 'title' => __('Right outcomes'), 'hint' => __('Share of right outcomes, with a tip in at least :n matchdays.', ['n' => $accuracy['min'] ?? 1]),
            'list' => array_map(fn (array $row) => ['user_id' => $row['user_id'], 'value' => $row['percent'].'%', 'note' => __(':hits of :tips outcomes', ['hits' => $row['outcome'], 'tips' => $row['tips']])], $accuracy['rows'] ?? [])];

        // Najdłuższa seria trafionych rozstrzygnięć w kolejnych kolejkach.
        $streaks = $tips->groupBy('user_id')->map(function ($rows, $userId) use ($order) {
            $hit = $rows->where('outcome', true)->pluck('matchday_id')->flip();
            [$best, $run] = [0, 0];
            foreach ($order as $matchdayId) {
                $run = isset($hit[$matchdayId]) ? $run + 1 : 0;
                $best = max($best, $run);
            }

            return ['user_id' => (int) $userId, 'streak' => $best];
        })->filter(fn (array $row) => $row['streak'] > 1);
        $boards[] = ['key' => 'streak', 'title' => __('Longest run'), 'hint' => __('Right outcomes in a row, matchday after matchday.'),
            'list' => $streaks->sortBy([['streak', 'desc'], ['user_id', 'asc']])->take(5)
                ->map(fn (array $row) => ['user_id' => $row['user_id'], 'value' => (string) $row['streak'], 'note' => ''])
                ->values()->all()];

        // Gole i asysty oraz czyste konta zawodników ze składów (rozliczone wybory graczy).
        $picks = DesignatedPlayer::whereIn('matchday_id', $played->keys())->whereNotNull('user_id')->where('counted', true)
            ->selectRaw('user_id, SUM(goals) as goals, SUM(assists) as assists, SUM(CASE WHEN clean_sheet THEN 1 ELSE 0 END) as cleans')
            ->groupBy('user_id')->get()
            ->map(fn ($row) => ['user_id' => (int) $row->getAttribute('user_id'), 'goals' => (int) $row->getAttribute('goals'), 'assists' => (int) $row->getAttribute('assists'), 'cleans' => (int) $row->getAttribute('cleans')]);
        $boards[] = ['key' => 'players', 'title' => __('Goals and assists'), 'hint' => __('Goals and assists of the Lech players fielded in the squads.'),
            'list' => $picks->filter(fn (array $row) => $row['goals'] + $row['assists'] > 0)
                ->sortBy([fn (array $a, array $b) => ($b['goals'] + $b['assists']) <=> ($a['goals'] + $a['assists']), ['goals', 'desc'], ['user_id', 'asc']])->take(5)
                ->map(fn (array $row) => ['user_id' => $row['user_id'], 'value' => (string) ($row['goals'] + $row['assists']), 'note' => '⚽ '.$row['goals'].' · 🅰 '.$row['assists']])
                ->values()->all()];
        $boards[] = ['key' => 'clean', 'title' => __('Clean sheets'), 'hint' => __('Clean sheets of the goalkeepers and defenders fielded in the squads.'),
            'list' => $picks->filter(fn (array $row) => $row['cleans'] > 0)
                ->sortBy([['cleans', 'desc'], ['user_id', 'asc']])->take(5)
                ->map(fn (array $row) => ['user_id' => $row['user_id'], 'value' => (string) $row['cleans'], 'note' => ''])
                ->values()->all()];

        // Bilans pytań: trafione odpowiedzi w rozstrzygniętych pytaniach (bez unieważnionych).
        $answers = QuestionAnswer::query()
            ->join('matchday_questions', 'matchday_questions.id', '=', 'question_answers.matchday_question_id')
            ->whereIn('matchday_questions.matchday_id', $played->keys())
            ->whereNotNull('matchday_questions.correct')->where('matchday_questions.voided', false)
            ->selectRaw('question_answers.user_id as user_id, COUNT(*) as answers, SUM(CASE WHEN question_answers.answer = matchday_questions.correct THEN 1 ELSE 0 END) as hits')
            ->groupBy('question_answers.user_id')->get()
            ->map(fn ($row) => ['user_id' => (int) $row->getAttribute('user_id'), 'answers' => (int) $row->getAttribute('answers'), 'hits' => (int) $row->getAttribute('hits')]);
        $boards[] = ['key' => 'questions', 'title' => __('Questions'), 'hint' => __('Most right answers to the matchday questions.'),
            'list' => $answers->filter(fn (array $row) => $row['hits'] > 0)
                ->sortBy([['hits', 'desc'], ['answers', 'asc'], ['user_id', 'asc']])->take(5)
                ->map(fn (array $row) => ['user_id' => $row['user_id'], 'value' => (string) $row['hits'], 'note' => __(':hits of :answers', ['hits' => $row['hits'], 'answers' => $row['answers']])])
                ->values()->all()];

        $boards = array_values(array_filter($boards, fn (array $board) => $board['list'] !== []));
        $ids = array_unique(array_merge(...array_map(fn (array $board) => array_column($board['list'], 'user_id'), $boards ?: [['list' => []]])));
        $names = User::whereIn('id', $ids)->pluck('team_name', 'id');

        return array_map(fn (array $board) => [
            'key' => $board['key'],
            'title' => $board['title'],
            'hint' => $board['hint'],
            'rows' => array_map(fn (array $row) => ['team' => (string) ($names[$row['user_id']] ?? '—')] + $row, $board['list']),
        ], $boards);
    }

    /**
     * Rozliczone kolejki z wynikiem: jednego sezonu albo wszystkich.
     *
     * @return Collection<int, Matchday>
     */
    private static function played(?Season $season)
    {
        return Matchday::query()
            ->when($season, fn ($q) => $q->where('season_id', $season?->id))
            ->where('status', MatchdayStatus::Played->value)
            ->whereNotNull('lech_goals')->whereNotNull('opponent_goals')
            ->get(['id', 'season_id', 'number', 'lech_goals', 'opponent_goals'])->keyBy('id');
    }

    /**
     * Typy graczy w podanych kolejkach z rozstrzygnięciem (outcome, diff, exact, points).
     *
     * @param  Collection<int, Matchday>  $played
     * @return Collection<int, array{user_id: int, matchday_id: int, points: int, outcome: bool, diff: bool, exact: bool}>
     */
    private static function scoredTips($played)
    {
        if ($played->isEmpty()) {
            return collect();
        }

        return Tip::whereIn('matchday_id', $played->keys())->get(['matchday_id', 'user_id', 'lech_goals', 'opponent_goals'])
            ->map(function (Tip $tip) use ($played) {
                $real = $played[$tip->matchday_id];

                $score = Scoring::tip($tip->lech_goals, $tip->opponent_goals, (int) $real->lech_goals, (int) $real->opponent_goals);

                return ['user_id' => (int) $tip->user_id, 'matchday_id' => (int) $tip->matchday_id, 'points' => $score['points'],
                    'outcome' => $score['outcome'], 'diff' => $score['diff'], 'exact' => $score['exact']];
            });
    }

    /**
     * Liczby serwisu (zmieniają się rzadko): gracze, oddane typy, rozegrane pojedynki, zdobyte trofea.
     *
     * @return array<int, array{icon: string, value: int, label: string}>
     */
    public static function numbers(): array
    {
        // Same liczby w pamięci na minutę (wspólne dla wszystkich), etykiety w języku oglądającego.
        [$players, $tips, $duels, $trophies] = Cache::remember('home:numbers', 60, fn () => [
            Players::eligible()->count(),
            Tip::count(),
            Fixture::whereNotNull('home_goals')->count(),
            HallOfFameAward::whereNotNull('trophy')->count(),
        ]);

        return [
            ['icon' => 'users', 'value' => (int) $players, 'label' => __('Players')],
            ['icon' => 'pencil-square', 'value' => (int) $tips, 'label' => __('Tips given')],
            ['icon' => 'bolt', 'value' => (int) $duels, 'label' => __('Duels played')],
            ['icon' => 'trophy', 'value' => (int) $trophies, 'label' => __('Trophies won')],
        ];
    }
}
