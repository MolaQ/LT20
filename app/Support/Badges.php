<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\League;
use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\User;
use App\Models\UserBadge;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Odznaki za osiągnięcia (20.11.2026): czysty prestiż, bez punktów do Hall of Fame i tabel. Tylko gracze (bez botów).
 * Liczymy je z danych gry (typy, pytania, mecze w grze, kartki, zawodnicy, trofea, zaproszenia, polubienia; zakończone
 * sezony raz, potem z season_archives) po każdej rozliczonej kolejce i po zakończeniu sezonu. Odznaki z licznikiem mają trzy stopnie (brąz, srebro, złoto),
 * jednorazowe jeden. Lista do akceptacji: notes/odznaki (propozycja z 20.11.2026). Bywalec i Sparingowicz od 28.11.2026.
 */
final class Badges
{
    /** Kolory stopni: brąz, srebro, złoto. */
    public const TIER_COLORS = [1 => '#b7793e', 2 => '#9ca3af', 3 => '#eab308'];

    /** Odznaka „Prorok”: dokładny wynik, który typowało mniej niż tyle procent graczy. */
    private const PROPHET_PERCENT = 5;

    /** Odznaka „Pod prąd”: zwycięzcę (albo remis) typowało najwyżej tyle procent graczy. */
    private const AGAINST_PERCENT = 33;

    /** Odznaka „Kanonada”: tyle goli w jednym meczu. */
    private const GOALS_FEAST = 5;

    /**
     * Opis odznak: grupa, ikona (x-ui.icon), nazwa, za co i progi stopni.
     *
     * @return array<string, array{group: string, icon: string, label: string, rule: string, tiers: list<int>}>
     */
    public static function definitions(): array
    {
        return [
            'prophet' => ['group' => 'tips', 'icon' => 'eye', 'label' => __('Prophet'), 'rule' => __('An exact score tipped by fewer than 5% of players'), 'tiers' => [1, 3, 5]],
            'against' => ['group' => 'tips', 'icon' => 'bolt', 'label' => __('Against the tide'), 'rule' => __('The right winner or draw, backed by at most 33% of players'), 'tiers' => [1, 3, 5]],
            'sniper' => ['group' => 'tips', 'icon' => 'fire', 'label' => __('Tipping sniper'), 'rule' => __('Exact scores of the Lech match in one season'), 'tiers' => [3, 6, 9]],
            'streak' => ['group' => 'tips', 'icon' => 'link', 'label' => __('Streak'), 'rule' => __('Correct outcomes in consecutive matchdays'), 'tiers' => [3, 5, 9]],
            'full_house' => ['group' => 'tips', 'icon' => 'check-badge', 'label' => __('Full house'), 'rule' => __('The exact score and every question of a set right in one matchday'), 'tiers' => [1, 3, 5]],
            'know_it_all' => ['group' => 'tips', 'icon' => 'academic-cap', 'label' => __('Know-it-all'), 'rule' => __('Every question of a set right, matchdays in one season'), 'tiers' => [3, 6, 9]],
            'regular' => ['group' => 'tips', 'icon' => 'calendar', 'label' => __('Regular'), 'rule' => __('A tip in consecutive matchdays, also across seasons'), 'tiers' => [5, 10, 20]],
            'iron_fan' => ['group' => 'tips', 'icon' => 'calendar-days', 'label' => __('Iron fan'), 'rule' => __('A tip in every matchday of a season'), 'tiers' => [1, 3, 5]],
            'early_bird' => ['group' => 'tips', 'icon' => 'sun', 'label' => __('Early bird'), 'rule' => __('The first tip of the whole matchday'), 'tiers' => [1, 3, 5]],
            'no_visor' => ['group' => 'tips', 'icon' => 'swords', 'label' => __('No visor'), 'rule' => __('Every question of a set answered on attack'), 'tiers' => [1, 5, 10]],
            'double_guard' => ['group' => 'tips', 'icon' => 'shield', 'label' => __('Double guard'), 'rule' => __('Every question of a set answered on defense'), 'tiers' => [1, 5, 10]],

            'goal_feast' => ['group' => 'matches', 'icon' => 'swords', 'label' => __('Goal feast'), 'rule' => __('5 or more goals in one game'), 'tiers' => [1, 3, 5]],
            'wall' => ['group' => 'matches', 'icon' => 'shield', 'label' => __('The wall'), 'rule' => __('Games without a goal conceded in one season'), 'tiers' => [3, 6, 9]],
            'unbeaten' => ['group' => 'matches', 'icon' => 'shield-check', 'label' => __('Unbeaten'), 'rule' => __('A league season without a defeat'), 'tiers' => [1]],
            'perfect' => ['group' => 'matches', 'icon' => 'star', 'label' => __('Perfect season'), 'rule' => __('Every league game of a season won'), 'tiers' => [1]],
            'fair_play' => ['group' => 'matches', 'icon' => 'hand-raised', 'label' => __('Fair play'), 'rule' => __('A season without a red card of your players'), 'tiers' => [1, 3, 5]],
            'sparring' => ['group' => 'matches', 'icon' => 'arrows-right-left', 'label' => __('Sparring partner'), 'rule' => __('Friendlies won'), 'tiers' => [1, 5, 15]],
            'scout' => ['group' => 'matches', 'icon' => 'nosacz', 'label' => __('Talent scout'), 'rule' => __('Goals of the Lech players you fielded'), 'tiers' => [3, 10, 25]],

            'first_trophy' => ['group' => 'seasons', 'icon' => 'trophy', 'label' => __('First trophy'), 'rule' => __('The first trophy in your cabinet'), 'tiers' => [1]],
            'collector' => ['group' => 'seasons', 'icon' => 'archive-box', 'label' => __('Collector'), 'rule' => __('Different kinds of trophies'), 'tiers' => [3, 6, 10]],
            // Cztery pory roku (27.12.2026): różne trofea pór roku (YearSeasons), ta sama pora kilka razy liczy się raz.
            'four_seasons' => ['group' => 'seasons', 'icon' => 'sun', 'label' => __('Four seasons'), 'rule' => __('Different seasons of the year trophies (Spring Bud, Summer Sun, Golden Leaf, Winter Crystal)'), 'tiers' => [1, 2, 4]],
            'climber' => ['group' => 'seasons', 'icon' => 'arrow-trending-up', 'label' => __('Climber'), 'rule' => __('Promotions in a row'), 'tiers' => [1, 2, 3]],
            'giant_killer' => ['group' => 'seasons', 'icon' => 'battle', 'label' => __('Giant killer'), 'rule' => __('A cup win against a team from a higher league'), 'tiers' => [1, 3, 5]],
            'legend' => ['group' => 'seasons', 'icon' => 'sparkles', 'label' => __('Legend'), 'rule' => __('The whole Legends League season without being knocked out'), 'tiers' => [1]],
            'veteran' => ['group' => 'seasons', 'icon' => 'clock', 'label' => __('Veteran'), 'rule' => __('Seasons played'), 'tiers' => [3, 5, 10]],

            'ambassador' => ['group' => 'community', 'icon' => 'megaphone', 'label' => __('Ambassador'), 'rule' => __('Invited players with a confirmed account'), 'tiers' => [3, 10, 25]],
            'favourite' => ['group' => 'community', 'icon' => 'heart', 'label' => __('Favourite'), 'rule' => __('Likes of your club'), 'tiers' => [10, 50, 100]],
        ];
    }

    /** @return array<string, string> grupa => nazwa */
    public static function groups(): array
    {
        return [
            'tips' => __('Tipping'),
            'matches' => __('Games in the game'),
            'seasons' => __('Seasons and competitions'),
            'community' => __('Community'),
        ];
    }

    /** Stopień dla postępu: ile progów osiągnięto. */
    public static function tierFor(string $badge, int $progress): int
    {
        $tiers = self::definitions()[$badge]['tiers'] ?? [];

        return count(array_filter($tiers, fn (int $threshold) => $progress >= $threshold));
    }

    /** Kolor stopnia; odznaki jednorazowe zawsze złote. */
    public static function color(string $badge, int $tier): string
    {
        $max = count(self::definitions()[$badge]['tiers'] ?? [1]);

        return self::TIER_COLORS[$max === 1 ? 3 : max(1, min(3, $tier))];
    }

    /**
     * Odznaki gracza z postępem: klucz => definicja + progress, tier, next (następny próg albo null).
     *
     * @return array<string, array{group: string, icon: string, label: string, rule: string, tiers: list<int>, progress: int, tier: int, next: ?int}>
     */
    public static function forUser(int $userId): array
    {
        $rows = UserBadge::where('user_id', $userId)->get()->keyBy('badge');

        $out = [];
        foreach (self::definitions() as $key => $definition) {
            $row = $rows->get($key);
            $progress = $row instanceof UserBadge ? $row->progress : 0;
            $tier = $row instanceof UserBadge ? $row->tier : 0;
            $out[$key] = $definition + ['progress' => $progress, 'tier' => $tier, 'next' => $definition['tiers'][$tier] ?? null];
        }

        return $out;
    }

    /**
     * Odznaki zdobyte (albo podniesione o stopień) po danej kolejce: lista do grafiki kolejki.
     *
     * @return list<array{name: string, badge: string, label: string, tier: int, icon: string}>
     */
    public static function earnedIn(Matchday $matchday): array
    {
        $definitions = self::definitions();

        return array_values(UserBadge::where('matchday_id', $matchday->id)->where('tier', '>', 0)
            ->with('user:id,name,team_name')
            ->orderByDesc('tier')
            ->get()
            ->filter(fn (UserBadge $row) => isset($definitions[$row->badge]))
            ->map(function (UserBadge $row) use ($definitions) {
                $user = $row->user;

                return [
                    'name' => $user instanceof User ? (string) ($user->team_name ?: $user->name) : '',
                    'badge' => $row->badge,
                    'label' => $definitions[$row->badge]['label'],
                    'tier' => $row->tier,
                    'icon' => $definitions[$row->badge]['icon'],
                ];
            })
            ->all());
    }

    /**
     * Przelicza odznaki wszystkich graczy. Wzrost stopnia zapisuje z kolejką $matchday (null przy liczeniu wstecz).
     *
     * @return int liczba zapisanych wierszy
     */
    public static function rebuild(?Matchday $matchday = null): int
    {
        if (! Schema::hasTable('user_badges')) {
            return 0;
        }

        $progress = self::compute();
        $existing = UserBadge::all()->keyBy(fn (UserBadge $row) => $row->user_id.':'.$row->badge);
        // Dane zakończonych sezonów mogą pamiętać usunięte konta.
        $users = DB::table('users')->pluck('id', 'id');
        $now = now();
        $inserts = [];
        $updates = [];

        foreach ($progress as $userId => $badges) {
            if (! isset($users[$userId])) {
                continue;
            }
            foreach ($badges as $badge => $value) {
                $tier = self::tierFor($badge, $value);
                $row = $existing->get($userId.':'.$badge);
                if ($row instanceof UserBadge) {
                    if ($row->progress === $value && $row->tier === $tier) {
                        continue;
                    }
                    $updates[$row->id] = ['progress' => $value, 'tier' => $tier]
                        + ($tier > $row->tier ? ['earned_at' => $now, 'matchday_id' => $matchday?->id] : []);
                } else {
                    $inserts[] = ['user_id' => $userId, 'badge' => $badge, 'progress' => $value, 'tier' => $tier,
                        'earned_at' => $tier > 0 ? $now : null, 'matchday_id' => $tier > 0 ? $matchday?->id : null,
                        'created_at' => $now, 'updated_at' => $now];
                }
            }
        }

        // Zapis hurtem (22.12.2026) zamiast osobnego zapytania na każdą odznakę każdego gracza.
        foreach (array_chunk($inserts, 500) as $chunk) {
            UserBadge::insert($chunk);
        }
        BulkUpdate::byId('user_badges', $updates);

        return count($inserts) + count($updates);
    }

    /**
     * Postęp każdej odznaki: user_id => [odznaka => wartość]. Zera pomijamy.
     *
     * @return array<int, array<string, int>>
     */
    public static function compute(): array
    {
        $out = [];
        $put = function (int $userId, string $badge, int $value) use (&$out): void {
            if ($value > 0) {
                $out[$userId][$badge] = max($out[$userId][$badge] ?? 0, $value);
            }
        };

        self::tips($put);
        self::matches($put);
        self::seasons($put);
        self::community($put);
        self::friendlies($put);

        return $out;
    }

    /**
     * Rozegrane kolejki z wynikiem, od najstarszej: id => [season_id, wynik].
     *
     * @return array<int, array{season: int, lech: int, opponent: int}>
     */
    private static function playedMatchdays(): array
    {
        $rows = DB::table('matchdays')
            ->join('seasons', 'seasons.id', '=', 'matchdays.season_id')
            ->where('matchdays.status', MatchdayStatus::Played->value)
            ->whereNotNull('matchdays.lech_goals')->whereNotNull('matchdays.opponent_goals')
            ->orderBy('seasons.number')->orderBy('matchdays.number')
            ->get(['matchdays.id', 'matchdays.season_id', 'matchdays.lech_goals', 'matchdays.opponent_goals']);

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->id] = ['season' => (int) $row->season_id, 'lech' => (int) $row->lech_goals, 'opponent' => (int) $row->opponent_goals];
        }

        return $out;
    }

    /** Sparingi (App\Support\Friendlies): wygrane mecze towarzyskie. */
    private static function friendlies(callable $put): void
    {
        if (! Schema::hasTable('friendlies')) {
            return;
        }

        $wins = [];
        foreach (DB::table('friendlies')->whereNotNull('settled_at')->whereNotNull('opponent_id')->get(['challenger_id', 'opponent_id', 'challenger_goals', 'opponent_goals']) as $row) {
            if ((int) $row->challenger_goals !== (int) $row->opponent_goals) {
                $winner = (int) $row->challenger_goals > (int) $row->opponent_goals ? (int) $row->challenger_id : (int) $row->opponent_id;
                $wins[$winner] = ($wins[$winner] ?? 0) + 1;
            }
        }
        foreach ($wins as $userId => $value) {
            $put($userId, 'sparring', $value);
        }
    }

    /** @return list<int> id zakończonych sezonów */
    private static function finishedSeasons(): array
    {
        return array_values(array_map('intval', DB::table('seasons')->where('status', SeasonStatus::Finished->value)->pluck('id')->all()));
    }

    /** Typy i pytania: prorok, pod prąd, snajper, seria, komplet, wszystkowiedzący, żelazny kibic, ranny ptaszek. */
    private static function tips(callable $put): void
    {
        $seasons = [];
        foreach (self::playedMatchdays() as $id => $matchday) {
            $seasons[$matchday['season']][$id] = $matchday;
        }

        $finished = self::finishedSeasons();
        $parts = [];
        $users = [];
        foreach ($seasons as $seasonId => $played) {
            $parts[$seasonId] = self::seasonPart($seasonId, 'badges-tips', $finished, fn (): array => self::seasonTips($played, in_array($seasonId, $finished, true)));
            $users += $parts[$seasonId];
        }

        foreach (array_keys($users) as $userId) {
            $sum = ['prophet' => 0, 'against' => 0, 'early_bird' => 0, 'no_visor' => 0, 'double_guard' => 0, 'full_house' => 0, 'iron_fan' => 0];
            $sniper = 0;
            $know = 0;
            // Przebieg kolejek gracza od początku gry: 0 = bez typu, 1 = typ, 2 = typ z trafionym rozstrzygnięciem.
            $run = '';
            foreach ($seasons as $seasonId => $played) {
                $part = $parts[$seasonId][$userId] ?? [];
                foreach ($sum as $badge => $value) {
                    $sum[$badge] = $value + (int) ($part[$badge] ?? 0);
                }
                $sniper = max($sniper, (int) ($part['exact'] ?? 0));
                $know = max($know, (int) ($part['know'] ?? 0));
                $run .= $part['run'] ?? str_repeat('0', count($played));
            }

            foreach ($sum as $badge => $value) {
                $put($userId, $badge, $value);
            }
            // Snajper: najlepszy sezon pod względem dokładnych wyników.
            $put($userId, 'sniper', $sniper);
            // Wszystkowiedzący: tylko gracz z choć jednym typem.
            $put($userId, 'know_it_all', trim($run, '0') === '' ? 0 : $know);
            // Seria: kolejne rozegrane kolejki z trafionym rozstrzygnięciem (brak typu przerywa serię).
            $put($userId, 'streak', max(array_map('strlen', explode('0', strtr($run, '1', '0')))));
            // Bywalec: kolejne rozegrane kolejki z typem (także przez granicę sezonów).
            $put($userId, 'regular', max(array_map('strlen', explode('0', $run))));
        }
    }

    /**
     * Część odznak policzona z jednego sezonu (22.12.2026). Zakończony sezon już się nie zmienia, więc liczy się raz
     * i leży w season_archives; trwający liczy się od nowa po każdej kolejce.
     *
     * @param  list<int>  $finished
     * @param  Closure(): array<int, array<string, int|string>>  $compute
     * @return array<int, array<string, int|string>>
     */
    private static function seasonPart(int $seasonId, string $key, array $finished, Closure $compute): array
    {
        /** @var array<int, array<string, int|string>> */
        return in_array($seasonId, $finished, true) ? SeasonArchive::remember($seasonId, $key, $compute) : $compute();
    }

    /**
     * Typy i pytania jednego sezonu: gracz => liczniki i przebieg kolejek („run”, znak na kolejkę).
     *
     * @param  array<int, array{season: int, lech: int, opponent: int}>  $played  rozegrane kolejki sezonu po kolei
     * @return array<int, array<string, int|string>>
     */
    private static function seasonTips(array $played, bool $finished): array
    {
        $tips = DB::table('tips')->whereIn('matchday_id', array_keys($played))
            ->get(['matchday_id', 'user_id', 'lech_goals', 'opponent_goals', 'save_order']);

        // Kolejka => typy; gracz => kolejka => [rozstrzygnięcie, dokładny].
        $byMatchday = [];
        foreach ($tips as $tip) {
            $byMatchday[(int) $tip->matchday_id][] = $tip;
        }

        $out = [];
        $add = function (int $userId, string $key, int $value) use (&$out): void {
            if ($value > 0) {
                $out[$userId][$key] = ($out[$userId][$key] ?? 0) + $value;
            }
        };

        $hits = [];
        foreach ($byMatchday as $matchdayId => $list) {
            $real = $played[$matchdayId];
            $total = count($list);
            $scores = [];
            $outcomes = [];
            foreach ($list as $tip) {
                $scores[$tip->lech_goals.':'.$tip->opponent_goals] = ($scores[$tip->lech_goals.':'.$tip->opponent_goals] ?? 0) + 1;
                $sign = $tip->lech_goals <=> $tip->opponent_goals;
                $outcomes[$sign] = ($outcomes[$sign] ?? 0) + 1;
            }

            $first = null;
            foreach ($list as $tip) {
                $userId = (int) $tip->user_id;
                $result = Scoring::tip((int) $tip->lech_goals, (int) $tip->opponent_goals, $real['lech'], $real['opponent']);
                $hits[$userId][$matchdayId] = $result;

                if ($result['exact'] && self::PROPHET_PERCENT * $total > $scores[$tip->lech_goals.':'.$tip->opponent_goals] * 100) {
                    $add($userId, 'prophet', 1);
                }
                if ($result['outcome'] && self::AGAINST_PERCENT * $total >= ($outcomes[$tip->lech_goals <=> $tip->opponent_goals] ?? 0) * 100) {
                    $add($userId, 'against', 1);
                }
                if ($tip->save_order !== null && ($first === null || (int) $tip->save_order < (int) $first->save_order)) {
                    $first = $tip;
                }
            }
            if ($first !== null) {
                $add((int) $first->user_id, 'early_bird', 1);
            }
        }

        foreach (self::oneSidedSets(array_keys($played)) as $userId => $sides) {
            $add($userId, 'no_visor', $sides['attack'] ?? 0);
            $add($userId, 'double_guard', $sides['defense'] ?? 0);
        }

        // Komplet i wszystkowiedzący (pytania z zestawu bez błędu).
        foreach (self::perfectQuestionSets(array_keys($played)) as $userId => $matchdays) {
            foreach ($matchdays as $matchdayId) {
                $add($userId, 'know', 1);
                $add($userId, 'full_house', (int) ($hits[$userId][$matchdayId]['exact'] ?? false));
            }
        }

        foreach ($hits as $userId => $matchdays) {
            $run = '';
            foreach (array_keys($played) as $matchdayId) {
                $result = $matchdays[$matchdayId] ?? null;
                $run .= $result === null ? '0' : ($result['outcome'] ? '2' : '1');
                $add($userId, 'exact', (int) ($result['exact'] ?? false));
            }
            $out[$userId]['run'] = $run;
            // Żelazny kibic: typ w każdej rozegranej kolejce zakończonego sezonu.
            $add($userId, 'iron_fan', (int) ($finished && ! str_contains($run, '0')));
        }

        return $out;
    }

    /**
     * Zestawy pytań (pełne, PER_SET pytań bez unieważnionych) z każdą odpowiedzią po jednej stronie:
     * user_id => ['attack' => liczba, 'defense' => liczba]. Bez przyłbicy i podwójna garda.
     *
     * @param  list<int>  $matchdayIds
     * @return array<int, array<string, int>>
     */
    private static function oneSidedSets(array $matchdayIds): array
    {
        $questions = DB::table('matchday_questions')->whereIn('matchday_id', $matchdayIds)
            ->where('voided', false)
            ->get(['id', 'matchday_id', 'score_set'])
            ->keyBy('id');
        if ($questions->isEmpty()) {
            return [];
        }

        $setSize = [];
        foreach ($questions as $question) {
            $key = $question->matchday_id.':'.$question->score_set;
            $setSize[$key] = ($setSize[$key] ?? 0) + 1;
        }

        // Gracz => kolejka:zestaw => strona => liczba odpowiedzi.
        $sides = [];
        $answers = DB::table('question_answers')->whereIn('matchday_question_id', $questions->keys())
            ->get(['matchday_question_id', 'user_id', 'score_set', 'side']);
        foreach ($answers as $answer) {
            $key = $questions[$answer->matchday_question_id]->matchday_id.':'.$answer->score_set;
            $userId = (int) $answer->user_id;
            $sides[$userId][$key][(string) $answer->side] = ($sides[$userId][$key][(string) $answer->side] ?? 0) + 1;
        }

        $out = [];
        foreach ($sides as $userId => $sets) {
            foreach ($sets as $key => $bySide) {
                $size = $setSize[$key] ?? 0;
                if ($size < Questions::PER_SET || count($bySide) !== 1) {
                    continue;
                }
                $side = (string) array_key_first($bySide);
                if ($bySide[$side] === $size) {
                    $out[$userId][$side] = ($out[$userId][$side] ?? 0) + 1;
                }
            }
        }

        return $out;
    }

    /**
     * Kolejki, w których gracz trafił wszystkie pytania co najmniej jednego zestawu: user_id => lista id kolejek.
     *
     * @param  list<int>  $matchdayIds
     * @return array<int, list<int>>
     */
    private static function perfectQuestionSets(array $matchdayIds): array
    {
        $questions = DB::table('matchday_questions')->whereIn('matchday_id', $matchdayIds)
            ->where('voided', false)->whereNotNull('correct')
            ->get(['id', 'matchday_id', 'score_set', 'correct'])
            ->keyBy('id');
        if ($questions->isEmpty()) {
            return [];
        }

        // Liczba pytań w zestawie kolejki.
        $setSize = [];
        foreach ($questions as $question) {
            $key = $question->matchday_id.':'.$question->score_set;
            $setSize[$key] = ($setSize[$key] ?? 0) + 1;
        }

        $right = [];
        $answers = DB::table('question_answers')->whereIn('matchday_question_id', $questions->keys())
            ->get(['matchday_question_id', 'user_id', 'answer']);
        foreach ($answers as $answer) {
            $question = $questions[$answer->matchday_question_id];
            if ((bool) $answer->answer === (bool) $question->correct) {
                $key = $question->matchday_id.':'.$question->score_set;
                $right[(int) $answer->user_id][$key] = ($right[(int) $answer->user_id][$key] ?? 0) + 1;
            }
        }

        $out = [];
        foreach ($right as $userId => $sets) {
            $matchdays = [];
            foreach ($sets as $key => $count) {
                if ($count === $setSize[$key]) {
                    $matchdays[(int) explode(':', $key)[0]] = true;
                }
            }
            $out[$userId] = array_keys($matchdays);
        }

        return $out;
    }

    /** Mecze w grze: kanonada, mur, niepokonany, komplet zwycięstw, fair play, łowca talentów. */
    private static function matches(callable $put): void
    {
        $finished = self::finishedSeasons();
        $sum = [];
        foreach (DB::table('competitions')->distinct()->pluck('season_id') as $seasonId) {
            $seasonId = (int) $seasonId;
            foreach (self::seasonPart($seasonId, 'badges-matches', $finished, fn (): array => self::seasonMatches($seasonId, in_array($seasonId, $finished, true))) as $userId => $part) {
                foreach ($part as $badge => $value) {
                    // Najlepszy sezon (mur) albo suma sezonów; niepokonany i komplet zwycięstw są jednorazowe.
                    if (in_array($badge, ['wall', 'unbeaten', 'perfect'], true)) {
                        $put($userId, $badge, (int) $value);
                    } else {
                        $sum[$badge][$userId] = ($sum[$badge][$userId] ?? 0) + (int) $value;
                    }
                }
            }
        }
        foreach ($sum as $badge => $users) {
            foreach ($users as $userId => $value) {
                $put($userId, $badge, $value);
            }
        }

        // Łowca talentów: gole wystawionych zawodników (Gwiazdy gry, wiersze wszystkich sezonów).
        if (Schema::hasTable('star_stats')) {
            $goals = DB::table('star_stats')->where('season_id', 0)
                ->selectRaw('user_id, SUM(goals) as goals')->groupBy('user_id')->get();
            foreach ($goals as $row) {
                $put((int) $row->user_id, 'scout', (int) $row->goals);
            }
        }
    }

    /**
     * Mecze jednego sezonu: gracz => odznaka => wartość.
     *
     * @return array<int, array<string, int>>
     */
    private static function seasonMatches(int $seasonId, bool $finished): array
    {
        $fixtures = DB::table('fixtures')
            ->join('competitions', 'competitions.id', '=', 'fixtures.competition_id')
            ->where('competitions.season_id', $seasonId)
            ->whereNotNull('fixtures.home_goals')->whereNotNull('fixtures.away_goals')
            ->get(['fixtures.home_entry_id', 'fixtures.away_entry_id', 'fixtures.home_goals', 'fixtures.away_goals',
                'fixtures.winner_entry_id', 'competitions.id as competition_id', 'competitions.type']);

        $entries = DB::table('competition_entries')
            ->join('season_teams', 'season_teams.id', '=', 'competition_entries.season_team_id')
            ->where('season_teams.season_id', $seasonId)
            ->whereNotNull('season_teams.user_id')
            ->get(['competition_entries.id', 'competition_entries.eliminated_round', 'season_teams.user_id', 'season_teams.position'])
            ->keyBy('id');
        $positions = DB::table('competition_entries')
            ->join('season_teams', 'season_teams.id', '=', 'competition_entries.season_team_id')
            ->where('season_teams.season_id', $seasonId)
            ->pluck('season_teams.position', 'competition_entries.id');

        $out = [];
        $add = function (int $userId, string $key) use (&$out): void {
            $out[$userId][$key] = ($out[$userId][$key] ?? 0) + 1;
        };
        $league = [];
        $cups = [CompetitionType::Cup->value, CompetitionType::Champions->value, CompetitionType::Europa->value, CompetitionType::Conference->value];
        foreach ($fixtures as $f) {
            foreach ([[$f->home_entry_id, (int) $f->home_goals, (int) $f->away_goals, $f->away_entry_id], [$f->away_entry_id, (int) $f->away_goals, (int) $f->home_goals, $f->home_entry_id]] as [$entryId, $for, $against, $opponentId]) {
                $entry = $entries[$entryId] ?? null;
                if ($entry === null) {
                    continue;
                }
                $userId = (int) $entry->user_id;
                if ($for >= self::GOALS_FEAST) {
                    $add($userId, 'goal_feast');
                }
                if ($against === 0) {
                    $add($userId, 'wall');
                }
                if ($finished && in_array($f->type, [CompetitionType::League->value, CompetitionType::Swiss->value], true)) {
                    $row = $league[$userId][(int) $f->competition_id] ?? ['played' => 0, 'won' => 0, 'lost' => 0];
                    $league[$userId][(int) $f->competition_id] = [
                        'played' => $row['played'] + 1,
                        'won' => $row['won'] + (int) ($for > $against),
                        'lost' => $row['lost'] + (int) ($for < $against),
                    ];
                }
                // Pogromca: wygrana w pucharze z zespołem z wyższej ligi (mniejszy numer poziomu).
                if (in_array($f->type, $cups, true) && (int) $f->winner_entry_id === (int) $entryId && isset($positions[$opponentId])) {
                    $mine = League::forPosition((int) $entry->position)->value;
                    $theirs = League::forPosition((int) $positions[$opponentId])->value;
                    if ($theirs < $mine) {
                        $add($userId, 'giant_killer');
                    }
                }
            }
        }

        if (! $finished) {
            return $out;
        }

        foreach ($league as $userId => $competitions) {
            foreach ($competitions as $row) {
                if ($row['played'] >= Matchday::PER_SEASON) {
                    if ($row['lost'] === 0) {
                        $out[$userId]['unbeaten'] = 1;
                    }
                    if ($row['won'] === $row['played']) {
                        $out[$userId]['perfect'] = 1;
                    }
                }
            }
        }

        // Liga Legend: cały zakończony sezon bez odpadnięcia.
        $legends = DB::table('competition_entries')
            ->join('competitions', 'competitions.id', '=', 'competition_entries.competition_id')
            ->join('season_teams', 'season_teams.id', '=', 'competition_entries.season_team_id')
            ->where('competitions.type', CompetitionType::Legends->value)
            ->where('competitions.season_id', $seasonId)
            ->whereNull('competition_entries.eliminated_round')
            ->whereNotNull('season_teams.user_id')
            ->pluck('season_teams.user_id');
        foreach ($legends as $userId) {
            $add((int) $userId, 'legend');
        }

        // Fair play: zakończony sezon z dorobkiem i bez czerwonej kartki.
        $cards = DB::table('team_scores')
            ->join('matchdays', 'matchdays.id', '=', 'team_scores.matchday_id')
            ->where('matchdays.season_id', $seasonId)
            ->whereNotNull('team_scores.user_id')
            ->selectRaw('team_scores.user_id, SUM(team_scores.red_cards) as red')
            ->groupBy('team_scores.user_id')
            ->get();
        foreach ($cards as $row) {
            if ((int) $row->red === 0) {
                $add((int) $row->user_id, 'fair_play');
            }
        }

        return $out;
    }

    /** Sezony: pierwsze trofeum, kolekcjoner, wspinacz, weteran. */
    private static function seasons(callable $put): void
    {
        $trophies = DB::table('hall_of_fame_awards')->whereNotNull('user_id')->whereNotNull('trophy')
            ->selectRaw('user_id, COUNT(*) as total, COUNT(DISTINCT trophy) as kinds')->groupBy('user_id')->get();
        foreach ($trophies as $row) {
            $put((int) $row->user_id, 'first_trophy', (int) ((int) $row->total > 0));
            $put((int) $row->user_id, 'collector', (int) $row->kinds);
        }

        $seasons = DB::table('hall_of_fame_awards')->whereNotNull('user_id')->whereIn('trophy', array_values(YearSeasons::TROPHIES))
            ->selectRaw('user_id, COUNT(DISTINCT trophy) as kinds')->groupBy('user_id')->get();
        foreach ($seasons as $row) {
            $put((int) $row->user_id, 'four_seasons', (int) $row->kinds);
        }

        $teams = DB::table('season_teams')
            ->join('seasons', 'seasons.id', '=', 'season_teams.season_id')
            ->whereNotNull('season_teams.user_id')
            ->where('seasons.status', '!=', SeasonStatus::Draft->value)
            ->orderBy('seasons.number')
            ->get(['season_teams.user_id', 'season_teams.position', 'seasons.number']);

        $history = [];
        foreach ($teams as $row) {
            $history[(int) $row->user_id][(int) $row->number] = League::forPosition((int) $row->position)->value;
        }

        foreach ($history as $userId => $tiers) {
            $put($userId, 'veteran', count($tiers));

            // Wspinacz: awanse (wyższa liga w kolejnym sezonie) jeden po drugim.
            $streak = 0;
            $best = 0;
            $previous = null;
            foreach ($tiers as $number => $tier) {
                if ($previous !== null && $previous[0] === $number - 1 && $tier < $previous[1]) {
                    $streak++;
                } else {
                    $streak = 0;
                }
                $best = max($best, $streak);
                $previous = [$number, $tier];
            }
            $put($userId, 'climber', $best);
        }
    }

    /** Społeczność: ambasador (zaproszenia), ulubieniec (polubienia klubu). */
    private static function community(callable $put): void
    {
        $invited = DB::table('users')->whereNotNull('referred_by')->whereNotNull('email_verified_at')
            ->selectRaw('referred_by, COUNT(*) as total')->groupBy('referred_by')->get();
        foreach ($invited as $row) {
            $put((int) $row->referred_by, 'ambassador', (int) $row->total);
        }

        $likes = DB::table('team_likes')->selectRaw('user_id, COUNT(*) as total')->groupBy('user_id')->get();
        foreach ($likes as $row) {
            $put((int) $row->user_id, 'favourite', (int) $row->total);
        }
    }
}
