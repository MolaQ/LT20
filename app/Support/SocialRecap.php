<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\News;
use App\Models\QuestionAnswer;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\SocialAccount;
use App\Models\SocialSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Seria wpisów po kolejce (03.12.2026): po rozliczeniu kolejki (komplet wyników w najwyższej lidze,
 * SocialAutoPost::resultsCandidate) planujemy w SocialSchedule po jednym wpisie co pół godziny, od najbliższej pełnej
 * albo wpół do, w oknie 8:00–22:00 (co nie zmieści się do 22:00, idzie następnego dnia od 8:00).
 * Kolejność i wyłączone wpisy ustawia admin w panelu mediów (SocialAccount::recap). Wpis bez danych
 * (np. nikt nie przegrał z botem) pomijamy, długie listy dzielimy po równo na kilka grafik w jednym wpisie
 * (album na Facebooku, karuzela na Instagramie). Grafiki rysuje App\Support\RecapImage w chwili planowania.
 */
final class SocialRecap
{
    /** Okno publikacji serii (godziny lokalne). */
    public const FIRST_HOUR = 8;

    public const LAST_HOUR = 22;

    /** Odstęp między wpisami w minutach. */
    public const GAP = 30;

    /** Gole jednej drużyny w meczu, od których jest „10 pękła”. */
    public const TEN = 10;

    /** Ile pojedynków w „Hicie kolejki” i „Pogromie kolejki”. */
    private const TOP = 6;

    /** @return array<string, string> klucz => nazwa wpisu w panelu (domyślna kolejność) */
    public static function items(): array
    {
        return [
            'fans' => __('Fans vs reality'),
            'against' => __('Against the tide'),
            'ten' => __('10 down'),
            'thrillers' => __('Game of the matchday'),
            'routs' => __('Thrashing of the matchday'),
            'rags' => __('Wet rags'),
            'legends' => __('Out of the Legends League'),
            'visor' => __('No visor'),
            'guard' => __('Double guard'),
            'favourite' => __('Favourite of the matchday'),
            'answers' => __('Answers to the questions'),
            'badges' => __('Badges of the matchday'),
            'awards' => __('Race for the awards'),
            'tables' => __('Tables'),
            'next' => __('Next matchday'),
        ];
    }

    /**
     * Wpisy w kolejności z ustawień (nowe rodzaje na końcu) z informacją, czy są włączone.
     *
     * Sieci (06.12.2026): przy każdym wpisie osobno Facebook i Instagram (domyślnie oba).
     *
     * @return list<array{key: string, label: string, on: bool, networks: list<string>}>
     */
    public static function settings(?SocialAccount $account = null): array
    {
        $account ??= Facebook::account();
        $items = self::items();
        $saved = $account->recap ?? [];
        $order = array_values(array_unique(array_merge(array_intersect($saved['order'] ?? [], array_keys($items)), array_keys($items))));
        $off = $saved['off'] ?? [];
        $networks = $saved['networks'] ?? [];

        return array_map(fn (string $key) => [
            'key' => $key,
            'label' => $items[$key],
            'on' => ! in_array($key, $off, true),
            'networks' => array_values(array_intersect(self::networks(), $networks[$key] ?? self::networks())),
        ], $order);
    }

    /** Sieci, na które może iść wpis serii. */
    public const NETWORKS = ['facebook', 'instagram'];

    /**
     * Sieci do wyboru przy wpisie: Facebook i Instagram, a Threads tylko wtedy, gdy jest podłączony (15.12.2026).
     *
     * @return list<string>
     */
    public static function networks(): array
    {
        return Threads::account() ? [...self::NETWORKS, 'threads'] : self::NETWORKS;
    }

    /**
     * @param  list<string>  $order
     * @param  list<string>  $off
     * @param  array<string, list<string>>|null  $networks  klucz wpisu => sieci (null = bez zmian)
     */
    public static function save(SocialAccount $account, array $order, array $off, ?array $networks = null): void
    {
        $keys = array_keys(self::items());
        $saved = $account->recap ?? [];
        $networks ??= $saved['networks'] ?? [];
        $account->forceFill(['recap' => [
            'order' => array_values(array_intersect($order, $keys)),
            'off' => array_values(array_intersect($off, $keys)),
            'networks' => collect($networks)->only($keys)->map(fn ($list) => array_values(array_intersect(self::networks(), (array) $list)))->all(),
        ]])->save();
    }

    /** Czy seria dla kolejki jest już zaplanowana. */
    public static function planned(Matchday $matchday): bool
    {
        return SocialSchedule::where('source', SocialSchedule::RECAP)->where('matchday_id', $matchday->id)->exists();
    }

    /**
     * Zaplanowanie serii dla kolejki: włączone wpisy z danymi, co pół godziny od $from w oknie 8–22.
     * Zwraca liczbę zaplanowanych wpisów.
     */
    public static function plan(Matchday $matchday, ?Carbon $from = null): int
    {
        $at = self::firstSlot($from ?? Carbon::now());
        $count = 0;

        foreach (self::settings() as $item) {
            if (! $item['on'] || $item['networks'] === []) {
                continue;
            }
            foreach (self::build($item['key'], $matchday) as $post) {
                $paths = [];
                foreach ($post['images'] as $png) {
                    $path = 'social/recap-'.$matchday->id.'-'.$item['key'].'-'.Str::random(8).'.png';
                    Storage::disk(SocialSchedules::DISK)->put($path, $png);
                    $paths[] = $path;
                }
                SocialSchedule::create([
                    'source' => SocialSchedule::RECAP,
                    'matchday_id' => $matchday->id,
                    'recap' => $item['key'],
                    'image_path' => $paths[0] ?? null,
                    'images' => $paths,
                    'message' => $post['message'],
                    'link' => $post['link'],
                    // Oba: null, jak dotąd (Instagram zależy wtedy od przełącznika w panelu).
                    'networks' => count($item['networks']) === count(self::networks()) ? null : $item['networks'],
                    'publish_at' => $at,
                ]);
                $count++;
                $at = self::nextSlot($at);
            }
        }

        return $count;
    }

    /** Pierwszy termin: najbliższa pełna godzina albo wpół do, przesunięta do okna 8–22. */
    public static function firstSlot(Carbon $from): Carbon
    {
        $at = $from->copy()->second(0);
        $minutes = $at->minute === 0 || $at->minute === 30 ? $at->minute : ($at->minute < 30 ? 30 : 60);
        $at = $at->minute(0)->addMinutes($minutes);

        return self::inWindow($at);
    }

    public static function nextSlot(Carbon $at): Carbon
    {
        return self::inWindow($at->copy()->addMinutes(self::GAP));
    }

    private static function inWindow(Carbon $at): Carbon
    {
        if ($at->hour < self::FIRST_HOUR) {
            return $at->copy()->setTime(self::FIRST_HOUR, 0);
        }
        if ($at->hour > self::LAST_HOUR || ($at->hour === self::LAST_HOUR && $at->minute > 0)) {
            return $at->copy()->addDay()->setTime(self::FIRST_HOUR, 0);
        }

        return $at;
    }

    /**
     * Wpisy jednego rodzaju (zwykle jeden, przy tabelach po jednym na rozgrywki; pusty, gdy nie ma danych).
     *
     * @return list<array{message: string, images: list<string>, link: string}>
     */
    public static function build(string $key, Matchday $matchday): array
    {
        if (! Graphic::available()) {
            return [];
        }
        $season = Season::find($matchday->season_id);
        if (! $season) {
            return [];
        }
        $eyebrow = __('Matchday :n', ['n' => $matchday->number]);
        $results = fn (?Competition $c = null) => $c
            ? route('results', ['season_slug' => 'sezon-'.$season->number, 'competition_slug' => $c->slug(), 'round_slug' => 'kolejka-'.$matchday->number])
            : route('results');
        $one = fn (string $message, array $images, string $link) => $images === [] ? [] : [['message' => $message, 'images' => array_values($images), 'link' => $link]];

        switch ($key) {
            case 'fans':
                $tips = MatchdayInsights::tips($matchday);
                $scores = MatchdaySummary::scores($matchday);
                if ($tips['count'] === 0 || $matchday->lech_goals === null) {
                    return [];
                }
                $score = MatchdaySummary::score($matchday);
                $lines = array_filter([
                    $scores !== [] ? __('The most popular tip: :score (:percent%)', ['score' => $scores[0]['score'], 'percent' => $scores[0]['percent']]) : null,
                    __('Exact score: :n players', ['n' => (int) $tips['exact_count']]),
                    __('Correct outcome: :percent%', ['percent' => (int) $tips['outcome']]),
                ]);

                return $one(
                    __(':fixture :score. :n players tipped the exact score, :percent% got the outcome right. How did you do?', ['fixture' => $matchday->fixture, 'score' => $score, 'n' => (int) $tips['exact_count'], 'percent' => (int) $tips['outcome']]),
                    [RecapImage::hero($eyebrow, __('Fans vs reality'), $score, array_values($lines))],
                    $results(self::topLeague($season)),
                );

            case 'against':
                $against = MatchdayGraphics::against($matchday);
                if (! $against || $against['names'] === []) {
                    return [];
                }
                $subtitle = __('Only :percent% tipped :outcome.', ['percent' => $against['percent'], 'outcome' => $against['outcome']]);
                $rows = array_map(fn (string $name) => [$name], $against['names']);
                if ($against['more'] > 0) {
                    $rows[] = [__('and :n more', ['n' => $against['more']])];
                }

                return $one(
                    $subtitle.' '.__('Against the tide and they got it right: :names. Respect!', ['names' => implode(', ', $against['names'])]),
                    RecapImage::lists($eyebrow, __('Against the tide'), $subtitle, $rows),
                    route('results'),
                );

            case 'ten':
            case 'thrillers':
            case 'routs':
                return self::fixturesPost($key, $matchday, $eyebrow, $results);

            case 'rags':
                $rags = MatchdaySummary::wetRags($matchday);
                if ($rags === []) {
                    return [];
                }
                $rows = array_map(fn (array $r) => [$r['team'], __('vs :bot', ['bot' => $r['bot']]).' · '.$r['competition'], $r['score']], $rags);

                return $one(
                    __('Wet rags of matchday :n: :list. Beaten by a bot!', ['n' => $matchday->number, 'list' => collect($rags)->pluck('team')->implode(', ')]),
                    RecapImage::lists($eyebrow, __('Wet rags'), __('Lost to a bot'), $rows),
                    $results(),
                );

            case 'legends':
                $out = MatchdaySummary::legendsOut($matchday);
                $legends = Competition::where('season_id', $season->id)->where('type', CompetitionType::Legends->value)->first();
                if ($out === []) {
                    return [];
                }

                return $one(
                    __('Two defeats in one matchday and the adventure is over for: :names.', ['names' => implode(', ', $out)]),
                    RecapImage::lists($eyebrow, __('Out of the Legends League'), __('Two defeats in one matchday'), array_map(fn (string $n) => [$n], $out)),
                    $results($legends),
                );

            case 'visor':
            case 'guard':
                $teams = self::allOnOneSide($matchday, $key === 'visor' ? 'attack' : 'defense');
                if ($teams === []) {
                    return [];
                }
                $title = $key === 'visor' ? __('No visor') : __('Double guard');
                $subtitle = $key === 'visor'
                    ? trans_choice(':n team put all 5 answers into attack|:n teams put all 5 answers into attack', count($teams), ['n' => count($teams)])
                    : trans_choice(':n team put all 5 answers into defence|:n teams put all 5 answers into defence', count($teams), ['n' => count($teams)]);

                return $one(
                    $title.': '.$subtitle.'. '.implode(', ', array_column($teams, 0)),
                    RecapImage::lists($eyebrow, $title, $subtitle, $teams),
                    $results(),
                );

            case 'favourite':
                $set = MatchdayInsights::players($matchday)[CompetitionType::League->value] ?? null;
                $top = $set['top'][0] ?? null;
                if (! $top || $top['name'] === '') {
                    return [];
                }
                $lines = [__(':percent% of clubs fielded him (:n)', ['percent' => (int) $top['percent'], 'n' => $top['count']])];
                foreach (array_slice($set['top'], 1) as $i => $other) {
                    $lines[] = ($i + 2).'. '.$other['name'].' · '.(int) $other['percent'].'%';
                }

                return $one(
                    __('Favourite of matchday :n: :name, fielded by :percent% of clubs.', ['n' => $matchday->number, 'name' => $top['name'], 'percent' => (int) $top['percent']]),
                    [RecapImage::hero($eyebrow, __('Favourite of the matchday'), $top['name'], $lines)],
                    route('stars'),
                );

            case 'answers':
                $images = [];
                foreach (MatchdayGraphics::questions($matchday) as $set => $questions) {
                    $label = CompetitionType::tryFrom($set)?->label() ?? $set;
                    $images[] = RecapImage::answers($eyebrow, __('Answers'), $label, array_slice($questions, 0, 5));
                }

                return $one(
                    __('Matchday :n questions: the right answers. How did you do?', ['n' => $matchday->number]),
                    array_slice($images, 0, Instagram::CAROUSEL_MAX),
                    $results(),
                );

            case 'badges':
                $badges = Badges::earnedIn($matchday);
                if ($badges === []) {
                    return [];
                }
                $rows = array_map(fn (array $b) => [$b['name'], $b['label'], str_repeat('★', max(1, $b['tier']))], $badges);

                return $one(
                    __('New badges after matchday :n. Check yours in the game.', ['n' => $matchday->number]),
                    array_slice(RecapImage::lists($eyebrow, __('Badges of the matchday'), __('New and upgraded badges'), $rows), 0, Instagram::CAROUSEL_MAX),
                    route('hall-of-fame'),
                );

            case 'awards':
                $leaders = MatchdayGraphics::awardLeaders($season);
                if ($leaders === []) {
                    return [];
                }

                return $one(
                    __('Race for the awards: :list.', ['list' => collect($leaders)->map(fn ($l) => $l['label'].' – '.$l['name'])->implode(', ')]),
                    RecapImage::lists($eyebrow, __('Race for the awards'), __('Leaders after matchday :n', ['n' => $matchday->number]), array_map(fn (array $l) => [$l['name'], $l['label'], $l['value']], $leaders)),
                    route('awards'),
                );

            case 'tables':
                return self::tables($matchday, $season, $eyebrow, $results);

            case 'next':
                $next = Matchday::where('season_id', $season->id)->where('number', '>', $matchday->number)->where('is_draft', false)->orderBy('number')->first();
                $recap = News::published()->where('matchday_id', $matchday->id)->where('kind', News::RECAP)->first();
                if (! $next || ! $next->opponent) {
                    return [];
                }
                $lines = array_values(array_filter([
                    $next->kickoff_at?->translatedFormat('l, d.m · H:i'),
                    __('Tip the score and answer the questions'),
                ]));
                $message = __('Matchday :n: :fixture. Tipping is open!', ['n' => $next->number, 'fixture' => $next->fixture]);
                if ($recap) {
                    $message .= "\n\n".__('The full summary of matchday :n:', ['n' => $matchday->number]).' '.route('news.show', $recap);
                }

                return $one(
                    $message,
                    [RecapImage::hero(__('Matchday :n', ['n' => $next->number]), __('Next matchday'), (string) $next->opponent, $lines)],
                    route('tips'),
                );
        }

        return [];
    }

    /**
     * „10 pękła”, „Hit kolejki” (najwięcej goli) i „Pogrom kolejki” (najwyższe zwycięstwa) ze wszystkich rozgrywek.
     *
     * @param  callable(?Competition=): string  $results
     * @return list<array{message: string, images: list<string>, link: string}>
     */
    private static function fixturesPost(string $key, Matchday $matchday, string $eyebrow, callable $results): array
    {
        $competitions = Competition::where('season_id', $matchday->season_id)->get()->keyBy('id');
        $fixtures = Fixture::whereIn('competition_id', $competitions->keys())->where('round', $matchday->number)
            ->whereNotNull('home_goals')->whereNotNull('away_goals')
            ->with(['home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name'])
            ->get()
            ->filter(fn (Fixture $f) => $f->home instanceof CompetitionEntry && $f->away instanceof CompetitionEntry);

        $row = function (Fixture $f) use ($competitions): array {
            $c = $competitions->get($f->competition_id);

            return [
                self::name($f->home).' – '.self::name($f->away),
                $c instanceof Competition ? ($c->name ?: $c->type->label()) : '',
                $f->home_goals.':'.$f->away_goals,
            ];
        };

        [$picked, $title, $subtitle, $message] = match ($key) {
            'ten' => [
                $fixtures->filter(fn (Fixture $f) => max((int) $f->home_goals, (int) $f->away_goals) >= self::TEN)->sortByDesc(fn (Fixture $f) => max($f->home_goals, $f->away_goals)),
                __('10 down'), __(':n or more goals of one team in a game', ['n' => self::TEN]),
                __('10 down! These teams scored :n or more goals in one game:', ['n' => self::TEN]),
            ],
            'thrillers' => [
                $fixtures->filter(fn (Fixture $f) => $f->home_goals + $f->away_goals > 0)->sortByDesc(fn (Fixture $f) => $f->home_goals + $f->away_goals)->take(self::TOP),
                __('Game of the matchday'), __('The games with the most goals'),
                __('Games of matchday :n with the most goals:', ['n' => $matchday->number]),
            ],
            default => [
                $fixtures->filter(fn (Fixture $f) => abs($f->home_goals - $f->away_goals) >= 3)->sortByDesc(fn (Fixture $f) => abs($f->home_goals - $f->away_goals))->take(self::TOP),
                __('Thrashing of the matchday'), __('The biggest wins'),
                __('The biggest wins of matchday :n:', ['n' => $matchday->number]),
            ],
        };

        /** @var Collection<int, Fixture> $picked */
        if ($picked->isEmpty()) {
            return [];
        }
        $rows = array_values($picked->map($row)->all());
        $list = implode(', ', array_map(fn (array $r) => $r[0].' '.$r[2], array_slice($rows, 0, 5)));

        return [[
            'message' => $message.' '.$list,
            'images' => array_slice(RecapImage::lists($eyebrow, $title, $subtitle, $rows), 0, Instagram::CAROUSEL_MAX),
            'link' => $results(),
        ]];
    }

    /**
     * Tabele po kolejce: ligi (bez podwórkowych, jest ich wiele), Liga Legend, Szwajcar; puchary jako wyniki rundy.
     *
     * @param  callable(?Competition=): string  $results
     * @return list<array{message: string, images: list<string>, link: string}>
     */
    private static function tables(Matchday $matchday, Season $season, string $eyebrow, callable $results): array
    {
        $out = [];
        $competitions = Competition::where('season_id', $season->id)->orderBy('type')->orderBy('tier')->orderBy('id')->get()
            ->reject(fn (Competition $c) => $c->isBackyard());

        foreach ($competitions as $competition) {
            $name = $competition->name ?: $competition->type->label();
            $played = Fixture::where('competition_id', $competition->id)->where('round', $matchday->number)->whereNotNull('home_goals')->exists();
            if (! $played) {
                continue;
            }

            if (in_array($competition->type, [CompetitionType::League, CompetitionType::Swiss, CompetitionType::Legends], true)) {
                $out[] = [
                    'message' => __(':competition: the table after matchday :n.', ['competition' => $name, 'n' => $matchday->number]),
                    'images' => [OgImage::table($competition, $matchday->number)],
                    'link' => $results($competition),
                ];

                continue;
            }

            // Puchary: wyniki rundy (para po parze).
            // Zwycięzca pary jasny, przegrany przygaszony; remis rozstrzygnięty „karnymi” (doświadczenie, potem czas typu) z ikonką i legendą.
            /** @var list<array{home: string, away: string, score: string, winner: ?string, penalties: bool}> $rows */
            $rows = Fixture::where('competition_id', $competition->id)->where('round', $matchday->number)->whereNotNull('home_goals')
                ->with(['home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name'])
                ->get()
                ->map(function (Fixture $f): array {
                    $winner = match (true) {
                        $f->winner_entry_id !== null && $f->winner_entry_id === $f->home_entry_id => 'home',
                        $f->winner_entry_id !== null && $f->winner_entry_id === $f->away_entry_id => 'away',
                        $f->home_goals > $f->away_goals => 'home',
                        $f->away_goals > $f->home_goals => 'away',
                        default => null,
                    };
                    $home = self::name($f->home);
                    $away = self::name($f->away);
                    $penalties = (bool) $f->decided_by_time && $winner !== null;

                    return [
                        'home' => $home,
                        'away' => $away,
                        'score' => $f->home_goals.':'.$f->away_goals,
                        'winner' => $winner,
                        'penalties' => $penalties,
                    ];
                })
                ->values()
                ->all();
            if ($rows === []) {
                continue;
            }
            $out[] = [
                'message' => __(':competition: the results of matchday :n.', ['competition' => $name, 'n' => $matchday->number]),
                'images' => array_slice(RecapImage::pairLists($eyebrow, $name, __('Results'), $rows), 0, Instagram::CAROUSEL_MAX),
                'link' => $results($competition),
            ];

            // Pary następnej rundy (15.12.2026), gdy są już rozlosowane: ten sam układ tablicy, „vs” zamiast wyniku.
            $nextRound = (int) Fixture::where('competition_id', $competition->id)->where('round', '>', $matchday->number)->whereNull('home_goals')->min('round');
            if ($nextRound > 0) {
                /** @var list<array{home: string, away: string, score: string, winner: ?string, penalties: bool}> $pairs */
                $pairs = Fixture::where('competition_id', $competition->id)->where('round', $nextRound)
                    ->whereNotNull('home_entry_id')->whereNotNull('away_entry_id')
                    ->with(['home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name'])
                    ->orderBy('id')
                    ->get()
                    ->map(fn (Fixture $f): array => ['home' => self::name($f->home), 'away' => self::name($f->away), 'score' => __('vs'), 'winner' => null, 'penalties' => false])
                    ->values()
                    ->all();
                if ($pairs !== []) {
                    $out[] = [
                        'message' => __(':competition: the pairs of matchday :n. Who goes through?', ['competition' => $name, 'n' => $nextRound]),
                        'images' => array_slice(RecapImage::pairLists(__('Matchday :n', ['n' => $nextRound]), $name, __('Next round pairs'), $pairs), 0, Instagram::CAROUSEL_MAX),
                        'link' => $results($competition),
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * Drużyny, które w jakimś zestawie pytań dały wszystkie odpowiedzi (5) na jedną stronę: atak albo obronę.
     *
     * @return list<array{0: string, 1: string}> [drużyna, zestaw]
     */
    public static function allOnOneSide(Matchday $matchday, string $side): array
    {
        $questions = MatchdayQuestion::where('matchday_id', $matchday->id)->where('voided', false)->get(['id', 'score_set']);
        $perSet = $questions->countBy('score_set');
        $answers = QuestionAnswer::whereIn('matchday_question_id', $questions->pluck('id'))
            ->join('users', 'users.id', '=', 'question_answers.user_id')
            ->get(['question_answers.user_id', 'question_answers.score_set', 'question_answers.side', 'users.team_name', 'users.name']);

        $out = [];
        foreach ($answers->groupBy(fn ($a) => $a->user_id.'|'.$a->score_set) as $group) {
            $first = $group->first();
            $total = (int) ($perSet[$first->score_set] ?? 0);
            if ($total < Questions::PER_SET || $group->count() < $total || $group->contains(fn ($a) => $a->side !== $side)) {
                continue;
            }
            $out[] = [
                (string) ($first->getAttribute('team_name') ?: $first->getAttribute('name')),
                CompetitionType::tryFrom((string) $first->score_set)?->label() ?? (string) $first->score_set,
            ];
        }
        usort($out, fn ($a, $b) => strcmp($a[0], $b[0]));

        return $out;
    }

    private static function name(mixed $entry): string
    {
        $team = $entry instanceof CompetitionEntry ? $entry->seasonTeam : null;

        return $team instanceof SeasonTeam ? $team->name : '';
    }

    private static function topLeague(Season $season): ?Competition
    {
        return Competition::where('season_id', $season->id)->where('type', CompetitionType::League->value)->orderBy('tier')->first();
    }
}
