<?php

namespace App\Support;

use App\Actions\Seasons\AwardHallOfFame;
use App\Enums\MatchdayStatus;
use App\Models\HallOfFameAward;
use App\Models\Matchday;
use App\Models\News;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\SystemEvent;
use App\Models\TrophyIcon;
use App\Models\User;
use App\Notifications\SeasonTrophyWon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Trofea pór roku (25.12.2026): kto w danej porze roku zbierze najwięcej punktów z samych typów (0–3 za mecz: rezultat,
 * różnica bramek, dokładny wynik, bez bonusów za skład i pytania), dostaje trofeum: Wiosenny Pąk, Letnie Słońce,
 * Złoty Liść albo Zimowy Kryształ. Pory roku to pełne miesiące: wiosna marzec–maj, lato czerwiec–sierpień,
 * jesień wrzesień–listopad, zima grudzień–luty (zima 2026 = grudzień 2026 – luty 2027). O porze decyduje data meczu
 * kolejki (kickoff_at), więc pora roku może obejmować kolejki z dwóch sezonów gry.
 * Remis (od 27.12.2026): mniej typów, a dalej trofeum dostają wszyscy ex aequo. Kolumny: dokładne (3 pkt), różnice (2 pkt),
 * rozstrzygnięcia (1 pkt).
 * Tylko gracze (bez botów), trofeum do gabloty bez punktów Hall of Fame.
 * Trofeum należy do sezonu gry, w którym rozegrano ostatnią kolejkę tej pory roku (homeSeasonId), i pojawia się
 * dopiero po końcu pory roku: AwardHallOfFame dopisuje je przy przeliczeniu tego sezonu, a polecenie
 * „trophies:year-seasons” (codziennie) przelicza ten sezon, jeśli pora roku skończyła się już po jego ostatniej kolejce.
 */
final class YearSeasons
{
    /** Pora roku => klucz trofeum (HallOfFame::trophies, ikona w panelu Hall of Fame). */
    public const TROPHIES = [
        'spring' => 'season_spring',
        'summer' => 'season_summer',
        'autumn' => 'season_autumn',
        'winter' => 'season_winter',
    ];

    /**
     * Najskuteczniejszy typer roku (2.4.179): najwięcej punktów z typów w roku kalendarzowym (styczeń–grudzień, data meczu
     * kolejki), te same zasady i remisy co w porach roku (ranking). Pamiątka do gabloty po końcu roku, bez punktów Hall of Fame;
     * należy do sezonu gry ostatniej kolejki roku, meta.period = „year 2026”.
     */
    public const YEAR_TROPHY = 'year_tipster';

    /** Pierwszy miesiąc pory roku. */
    private const START_MONTH = ['spring' => 3, 'summer' => 6, 'autumn' => 9, 'winter' => 12];

    /** Początek nazwy pliku rysowanej okładki artykułu (po nim artykuły rozpoznają, że okładka jest już nowa). */
    private const COVER_NAME = 'trofeum-pory-roku';

    /** @return array<string, string> klucz trofeum => nazwa */
    public static function labels(): array
    {
        return [
            'season_spring' => __('Spring Bud'),
            'season_summer' => __('Summer Sun'),
            'season_autumn' => __('Golden Leaf'),
            'season_winter' => __('Winter Crystal'),
        ];
    }

    /** Czy klucz to trofeum pory roku? */
    public static function isTrophy(?string $key): bool
    {
        return $key !== null && in_array($key, self::TROPHIES, true);
    }

    /**
     * Pora roku, w której wypada data.
     *
     * @return array{season: string, year: int, trophy: string, start: CarbonImmutable, end: CarbonImmutable}
     */
    public static function periodAt(CarbonInterface $at): array
    {
        $at = CarbonImmutable::instance($at)->setTimezone(config('app.timezone'));
        $month = (int) $at->month;
        $season = match (true) {
            $month >= 3 && $month <= 5 => 'spring',
            $month >= 6 && $month <= 8 => 'summer',
            $month >= 9 && $month <= 11 => 'autumn',
            default => 'winter',
        };
        // Styczeń i luty należą do zimy, która zaczęła się w grudniu poprzedniego roku.
        $year = $season === 'winter' && $month <= 2 ? $at->year - 1 : $at->year;

        return self::period($season, (int) $year);
    }

    /**
     * Pora roku o danym roku rozpoczęcia; end to pierwsza chwila następnej pory (bez niej).
     *
     * @return array{season: string, year: int, trophy: string, start: CarbonImmutable, end: CarbonImmutable}
     */
    public static function period(string $season, int $year): array
    {
        $start = CarbonImmutable::create($year, self::START_MONTH[$season], 1, 0, 0, 0, config('app.timezone'));

        return ['season' => $season, 'year' => $year, 'trophy' => self::TROPHIES[$season], 'start' => $start, 'end' => $start->addMonths(3)];
    }

    /**
     * Rok kalendarzowy jako okres klasyfikacji (najskuteczniejszy typer roku); end to 1 stycznia następnego roku.
     *
     * @return array{season: string, year: int, trophy: string, start: CarbonImmutable, end: CarbonImmutable}
     */
    public static function yearPeriod(int $year): array
    {
        $start = CarbonImmutable::create($year, 1, 1, 0, 0, 0, config('app.timezone'));

        return ['season' => 'year', 'year' => $year, 'trophy' => self::YEAR_TROPHY, 'start' => $start, 'end' => $start->addYear()];
    }

    /**
     * Bieżąca pora roku (wyścig o nagrody).
     *
     * @return array{season: string, year: int, trophy: string, start: CarbonImmutable, end: CarbonImmutable}
     */
    public static function current(?CarbonInterface $now = null): array
    {
        return self::periodAt($now ?? now());
    }

    /**
     * Nazwa pory roku z rokiem, np. „zima 2026/27”, „wiosna 2027”.
     *
     * @param  array{season: string, year: int}  $period
     */
    public static function periodLabel(array $period): string
    {
        $names = ['spring' => __('spring'), 'summer' => __('summer'), 'autumn' => __('autumn'), 'winter' => __('winter')];
        $year = $period['season'] === 'winter' ? $period['year'].'/'.substr((string) ($period['year'] + 1), -2) : (string) $period['year'];

        return $names[$period['season']].' '.$year;
    }

    /**
     * Opis zakładki bieżącej pory roku w wyścigu o nagrody (AwardRace::meta).
     *
     * @return array{label: string, icon: string, grad: string, short: string, rule: string, unit: string}
     */
    public static function raceMeta(?CarbonInterface $now = null): array
    {
        $period = self::current($now);
        $grad = ['spring' => 'from-green-600 to-emerald-400', 'summer' => 'from-orange-500 to-yellow-400',
            'autumn' => 'from-red-900 to-amber-700', 'winter' => 'from-sky-500 to-sky-200'][$period['season']];
        $months = ['spring' => __('March – May'), 'summer' => __('June – August'), 'autumn' => __('September – November'), 'winter' => __('December – February')][$period['season']];

        return [
            'label' => self::labels()[$period['trophy']],
            'icon' => 'calendar-days',
            'grad' => $grad,
            'short' => __('Points for the tip: :period', ['period' => self::periodLabel($period)]),
            'rule' => __('The most points for the tip (0–3 per match: outcome, goal difference, exact score) in the matches of :period (:months). Every season of the year is counted from zero. On a tie more exact scores win, then more goal differences, then fewer tips; if still level, everyone tied gets the trophy. Players only, without bots. The trophy goes to the trophy cabinet when the season of the year ends, without Hall of Fame points.', ['period' => self::periodLabel($period), 'months' => $months]),
            'unit' => __('Pts'),
        ];
    }

    /**
     * Klasyfikacja pory roku: rozegrane kolejki z meczem w tej porze, typy graczy (jeden wpis na kolejkę, choć gracz
     * ma wynik w kilku typach rozgrywek). Kolejność: punkty, dokładne wyniki, trafione różnice; rank wspólny przy
     * pełnym remisie.
     *
     * @param  array{start: CarbonInterface, end: CarbonInterface}  $period
     * @return list<array{user_id: int, points: int, exact: int, diff: int, outcome: int, tips: int, rank: int}>
     */
    public static function ranking(array $period): array
    {
        $perMatchday = DB::table('team_scores')
            ->join('matchdays', 'matchdays.id', '=', 'team_scores.matchday_id')
            ->whereNotNull('matchdays.season_id')
            ->where('matchdays.status', MatchdayStatus::Played->value)
            ->where('matchdays.kickoff_at', '>=', $period['start']->format('Y-m-d H:i:s'))
            ->where('matchdays.kickoff_at', '<', $period['end']->format('Y-m-d H:i:s'))
            ->whereNotNull('team_scores.user_id')
            ->where('team_scores.has_tip', true)
            ->groupBy('team_scores.matchday_id', 'team_scores.user_id')
            ->selectRaw('team_scores.user_id as user_id, max(team_scores.tip_points) as points')
            ->get();

        $users = [];
        foreach ($perMatchday as $row) {
            $id = (int) $row->user_id;
            $users[$id] ??= ['user_id' => $id, 'points' => 0, 'exact' => 0, 'diff' => 0, 'outcome' => 0, 'tips' => 0, 'rank' => 0];
            $points = (int) $row->points;
            $users[$id]['points'] += $points;
            // Rozbicie punktów (27.12.2026): dokładny wynik 3, różnica bramek 2, samo rozstrzygnięcie 1, więc kolumny się sumują.
            $part = [3 => 'exact', 2 => 'diff', 1 => 'outcome'][$points] ?? null;
            if ($part !== null) {
                $users[$id][$part]++;
            }
            $users[$id]['tips']++;
        }

        $rows = array_values($users);
        // Remis (27.12.2026, MolaQ): więcej dokładnych, potem więcej różnic, potem mniej typów, dalej wspólne miejsce.
        usort($rows, fn ($a, $b) => [$b['points'], $b['exact'], $b['diff'], $a['tips'], $a['user_id']] <=> [$a['points'], $a['exact'], $a['diff'], $b['tips'], $b['user_id']]);

        $previous = null;
        foreach ($rows as $i => &$row) {
            $key = [$row['points'], $row['exact'], $row['diff'], $row['tips']];
            $row['rank'] = $key === $previous ? $rows[$i - 1]['rank'] : $i + 1;
            $previous = $key;
        }
        unset($row);

        return $rows;
    }

    /**
     * Zdobywcy trofeum pory roku: wszyscy z 1. miejsca klasyfikacji, o ile mają jakiekolwiek punkty.
     *
     * @param  array{start: CarbonInterface, end: CarbonInterface}  $period
     * @return list<array{user_id: int, points: int, exact: int, diff: int, outcome: int, tips: int, rank: int}>
     */
    public static function winners(array $period): array
    {
        return array_values(array_filter(self::ranking($period), fn ($row) => $row['rank'] === 1 && $row['points'] > 0));
    }

    /**
     * Sezon gry, do którego należy trofeum pory roku: sezon ostatniej rozegranej kolejki z meczem w tej porze.
     *
     * @param  array{start: CarbonInterface, end: CarbonInterface}  $period
     */
    public static function homeSeasonId(array $period): ?int
    {
        $id = Matchday::query()
            ->whereNotNull('season_id')
            ->where('status', MatchdayStatus::Played)
            ->where('kickoff_at', '>=', $period['start'])
            ->where('kickoff_at', '<', $period['end'])
            ->orderByDesc('kickoff_at')
            ->value('season_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Wpisy trofeów pór roku dla sezonu gry (dla AwardHallOfFame): zakończone pory roku, których ostatnia kolejka
     * należy do tego sezonu.
     *
     * @return list<array{trophy: string, user_id: int, team_id: int|null, meta: array<string, mixed>}>
     */
    public static function awardsFor(Season $season, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $periods = [];
        $kickoffs = Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Played)->whereNotNull('kickoff_at')->pluck('kickoff_at');
        foreach ($kickoffs as $kickoff) {
            $at = $kickoff instanceof CarbonInterface ? $kickoff : CarbonImmutable::parse((string) $kickoff);
            $period = self::periodAt($at);
            $periods[self::periodKey($period)] = $period;
            // Najskuteczniejszy typer roku (2.4.179): rok kalendarzowy kolejki, liczony tak samo jak pora roku.
            $year = self::yearPeriod((int) CarbonImmutable::instance($at)->setTimezone(config('app.timezone'))->year);
            $periods[self::periodKey($year)] = $year;
        }

        $out = [];
        foreach ($periods as $period) {
            if ($period['end']->greaterThan($now) || self::homeSeasonId($period) !== $season->id) {
                continue; // pora roku trwa albo jej ostatnia kolejka była w innym sezonie
            }
            foreach (self::winners($period) as $winner) {
                $teamId = SeasonTeam::where('season_id', $season->id)->where('user_id', $winner['user_id'])->value('id');
                $out[] = [
                    'trophy' => $period['trophy'],
                    'user_id' => $winner['user_id'],
                    'team_id' => $teamId === null ? null : (int) $teamId,
                    'meta' => [
                        'period' => self::periodKey($period),
                        'points' => $winner['points'], 'exact' => $winner['exact'], 'diff' => $winner['diff'], 'outcome' => $winner['outcome'], 'tips' => $winner['tips'],
                    ],
                ];
            }
        }

        return $out;
    }

    /**
     * Klucz pory roku zapisywany w opisie trofeum (meta.period) i we wpisie aktualności, np. „autumn 2026”.
     *
     * @param  array{season: string, year: int}  $period
     */
    public static function periodKey(array $period): string
    {
        return $period['season'].' '.$period['year'];
    }

    /**
     * Zdobywcy trofeów pór roku zapisani w Hall of Fame, od najnowszej pory (sekcja na stronie nagród i grafika).
     *
     * @return list<array{period: array{season: string, year: int, trophy: string, start: CarbonImmutable, end: CarbonImmutable}, label: string, trophy: string, name: string, winners: list<array{user_id: int, name: string, points: int, exact: int, diff: int, outcome: int, tips: int}>}>
     */
    public static function honours(): array
    {
        $out = [];
        $awards = HallOfFameAward::with('user')->whereIn('trophy', array_values(self::TROPHIES))->whereNotNull('user_id')->orderBy('id')->get();
        foreach ($awards as $award) {
            [$season, $year] = array_pad(explode(' ', (string) ($award->meta['period'] ?? '')), 2, null);
            $user = $award->user;
            if (! isset(self::START_MONTH[$season]) || $year === null || ! $user instanceof User) {
                continue;
            }
            $key = $season.' '.$year;
            if (! isset($out[$key])) {
                $period = self::period($season, (int) $year);
                $out[$key] = ['period' => $period, 'label' => self::periodLabel($period), 'trophy' => $period['trophy'], 'name' => self::labels()[$period['trophy']], 'winners' => []];
            }
            $out[$key]['winners'][] = [
                'user_id' => (int) $award->user_id,
                'name' => (string) ($user->team_name ?: $user->name),
                'points' => (int) ($award->meta['points'] ?? 0), 'exact' => (int) ($award->meta['exact'] ?? 0),
                'diff' => (int) ($award->meta['diff'] ?? 0), 'outcome' => (int) ($award->meta['outcome'] ?? 0), 'tips' => (int) ($award->meta['tips'] ?? 0),
            ];
        }

        usort($out, fn (array $a, array $b) => $b['period']['start'] <=> $a['period']['start']);

        return $out;
    }

    /**
     * Dla polecenia „trophies:year-seasons”: wszystkie zakończone pory roku od pierwszej rozegranej kolejki gry (także te
     * sprzed wgrania trofeów). Jeśli pora miała zdobywcę, a jej trofeum nie jest jeszcze zapisane w sezonie ostatniej
     * kolejki, przelicza Hall of Fame tego sezonu (raz na sezon, przeliczenie obejmuje wszystkie jego pory). Potem ogłasza
     * zdobywców w aktualnościach gry (SystemFeed, kategoria trofeów) i powiadamia ich pushem i mailem, raz na porę roku.
     *
     * @return int liczba przeliczonych sezonów
     */
    public static function settleEnded(?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $first = Matchday::whereNotNull('season_id')->where('status', MatchdayStatus::Played)->whereNotNull('kickoff_at')->min('kickoff_at');
        if ($first === null) {
            return 0;
        }

        $done = [];
        $period = self::periodAt(CarbonImmutable::parse((string) $first, config('app.timezone')));
        while ($period['end']->lessThanOrEqualTo($now)) {
            $seasonId = self::homeSeasonId($period);
            if ($seasonId !== null && ! isset($done[$seasonId]) && self::winners($period) !== []) {
                $saved = HallOfFameAward::where('season_id', $seasonId)->where('trophy', $period['trophy'])->get()
                    ->contains(fn (HallOfFameAward $award) => ($award->meta['period'] ?? null) === self::periodKey($period));
                if (! $saved && ($season = Season::find($seasonId))) {
                    app(AwardHallOfFame::class)->handle($season);
                    $done[$seasonId] = true;
                }
            }
            $period = self::periodAt($period['end']);
        }

        // Najskuteczniejszy typer roku (2.4.179): każdy zakończony rok kalendarzowy, tak samo jak pory roku.
        $year = self::yearPeriod((int) CarbonImmutable::parse((string) $first, config('app.timezone'))->year);
        while ($year['end']->lessThanOrEqualTo($now)) {
            $seasonId = self::homeSeasonId($year);
            if ($seasonId !== null && ! isset($done[$seasonId]) && self::winners($year) !== []) {
                $saved = HallOfFameAward::where('season_id', $seasonId)->where('trophy', self::YEAR_TROPHY)->get()
                    ->contains(fn (HallOfFameAward $award) => ($award->meta['period'] ?? null) === self::periodKey($year));
                if (! $saved && ($season = Season::find($seasonId))) {
                    app(AwardHallOfFame::class)->handle($season);
                    $done[$seasonId] = true;
                }
            }
            $year = self::yearPeriod($year['year'] + 1);
        }

        self::announce();
        self::announceYear();
        self::articles();

        return count($done);
    }

    /**
     * Artykuł o zdobywcy (27.12.2026): news na stronie głównej dla każdej zapisanej pory roku, raz na porę (news.kind
     * SEASON_TROPHY i tytuł z porą roku). Okładka rysowana (granat, grafika trofeum z panelu bez białego tła). Pisany w głównym języku serwisu.
     *
     * @return int liczba nowych artykułów
     */
    public static function articles(): int
    {
        $previous = App::getLocale();
        App::setLocale((string) (array_key_first(config('club.locales', [])) ?: 'pl'));

        $count = 0;
        try {
            foreach (array_reverse(self::honours()) as $honour) {
                $title = __(':trophy for :period goes to :team', ['trophy' => $honour['name'], 'period' => $honour['label'],
                    'team' => implode(', ', array_column($honour['winners'], 'name'))]);
                $marker = self::periodKey($honour['period']);
                $existing = News::where('kind', News::SEASON_TROPHY)->get()
                    ->first(fn (News $news) => str_contains((string) $news->body, 'data-season="'.$marker.'"'));
                if ($existing) {
                    // Stara okładka z samej ikony trofeum (przycięta, białe tło): raz na nową, rysowaną.
                    if (! str_contains((string) $existing->cover, self::COVER_NAME) && ($cover = self::articleCover($honour))) {
                        NewsCover::delete($existing->cover);
                        $existing->update(['cover' => $cover]);
                    }

                    continue;
                }
                News::create([
                    'kind' => News::SEASON_TROPHY,
                    'title' => $title,
                    'lead' => self::articleLead($honour),
                    'cover' => self::articleCover($honour),
                    'body' => self::articleBody($honour, $marker),
                    'published_at' => now(),
                ]);
                $count++;
            }
        } catch (\Throwable $e) {
            report($e);
        } finally {
            App::setLocale($previous);
        }

        return $count;
    }

    /** @param  array{name: string, label: string, winners: list<array{name: string, points: int, tips: int}>}  $honour */
    private static function articleLead(array $honour): string
    {
        $winner = $honour['winners'][0];

        return count($honour['winners']) > 1
            ? __('The :trophy trophy for :period is shared: :teams finished level with :points pts for the tips.', [
                'trophy' => $honour['name'], 'period' => $honour['label'], 'teams' => implode(', ', array_column($honour['winners'], 'name')), 'points' => $winner['points']])
            : __(':team scored the most points for the tips in :period (:points pts in :tips matches) and wins the :trophy trophy.', [
                'team' => $winner['name'], 'period' => $honour['label'], 'points' => $winner['points'], 'tips' => $winner['tips'], 'trophy' => $honour['name']]);
    }

    /**
     * Treść: zdobywca z dokładnymi wynikami i różnicami, podium klasyfikacji pory roku, zasady i odsyłacz do wyścigu.
     *
     * @param  array{period: array{season: string, year: int, trophy: string, start: CarbonImmutable, end: CarbonImmutable}, name: string, label: string, winners: list<array{user_id: int, name: string, points: int, exact: int, diff: int, outcome: int, tips: int}>}  $honour
     */
    private static function articleBody(array $honour, string $marker): string
    {
        $e = fn (string $text) => e($text);
        $html = '<p data-season="'.$e($marker).'">';
        foreach ($honour['winners'] as $winner) {
            $html .= $e(__(':team: :points pts in :tips tips: exact score (3 pts) :exact, goal difference (2 pts) :diff, outcome (1 pt) :outcome.', [
                'team' => $winner['name'], 'points' => $winner['points'], 'exact' => $winner['exact'], 'diff' => $winner['diff'], 'outcome' => $winner['outcome'], 'tips' => $winner['tips']])).' ';
        }
        $html .= '</p>';

        $ranking = array_slice(self::ranking($honour['period']), 0, 5);
        $names = User::whereIn('id', array_column($ranking, 'user_id'))->get()->mapWithKeys(fn (User $u) => [$u->id => (string) ($u->team_name ?: $u->name)]);
        if ($ranking !== []) {
            $html .= '<h3>'.$e(__('Top of :period', ['period' => $honour['label']])).'</h3><ol>';
            foreach ($ranking as $row) {
                $html .= '<li>'.$e(($names[$row['user_id']] ?? '?').' · '.__(':points pts in :tips tips (3 pts × :exact, 2 pts × :diff, 1 pt × :outcome)', ['points' => $row['points'], 'tips' => $row['tips'], 'exact' => $row['exact'], 'diff' => $row['diff'], 'outcome' => $row['outcome']])).'</li>';
            }
            $html .= '</ol>';
        }

        $html .= '<p>'.$e(__('Every season of the year has its own trophy and is counted from zero: only the points for the tip (0–3 per match) count. On a tie more exact scores win, then more goal differences, then fewer tips; if still level, everyone tied gets the trophy.')).'</p>';
        $next = self::current();
        $html .= '<p><a href="'.e(route('awards', ['award_slug' => str_replace('_', '-', $next['trophy'])])).'">'
            .$e(__('The race for the :trophy is on: see the table', ['trophy' => self::labels()[$next['trophy']]])).'</a></p>';

        return $html;
    }

    /**
     * Okładka artykułu rysowana na serwerze (27.12.2026): granat, nazwa trofeum, pora roku, zdobywca i grafika trofeum
     * z panelu bez białego tła. Bez GD albo przy błędzie brak okładki.
     *
     * @param  array{period: array{season: string}, trophy: string, name: string, label: string, winners: list<array{name: string, points: int, tips: int}>}  $honour
     */
    private static function articleCover(array $honour): ?string
    {
        if (! Graphic::available()) {
            return null;
        }
        $path = TrophyIcon::where('key', $honour['trophy'])->value('path');
        $icon = $path ? Storage::disk('public')->path((string) $path) : null;
        $winner = $honour['winners'][0];
        try {
            $title = [
                'spring' => __('Best tipster of the spring'), 'summer' => __('Best tipster of the summer'),
                'autumn' => __('Best tipster of the autumn'), 'winter' => __('Best tipster of the winter'),
            ][$honour['period']['season']] ?? $honour['name'];
            $png = OgImage::seasonTrophyCover($honour['name'], $title, $honour['label'], implode(', ', array_column($honour['winners'], 'name')),
                __(':points pts in :tips tips', ['points' => $winner['points'], 'tips' => $winner['tips']]), $icon && is_file($icon) ? $icon : null);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return NewsCover::fromPng($png, self::COVER_NAME);
    }

    /**
     * Powiadomienie zdobywcy (27.12.2026): push, jeśli go włączył, i mail na potwierdzony adres. Błąd wysyłki tylko do logów,
     * żeby nie zatrzymał ogłoszeń pozostałych pór roku.
     *
     * @param  array{user_id: int, name: string, points: int, exact: int, diff: int, outcome: int, tips: int}  $winner
     * @param  array{name: string, label: string}  $honour
     */
    private static function notifyWinner(array $winner, array $honour, string $key): void
    {
        $user = User::find($winner['user_id']);
        if (! $user) {
            return;
        }
        try {
            Push::seasonTrophy($user, $honour['name'], $honour['label'], $winner['points'], $key);
            if ($user->email_verified_at !== null) {
                $user->notify((new SeasonTrophyWon($honour['name'], $honour['label'], $winner['points'], $winner['exact'], $winner['diff']))
                    ->locale($user->locale ?: config('app.locale')));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Stan wszystkich pór roku od pierwszej rozegranej kolejki (polecenie „trophies:year-seasons --report”): pora, liczba
     * rozegranych kolejek, czy się skończyła, zdobywcy z klasyfikacji i czy trofeum jest zapisane w Hall of Fame.
     *
     * @return list<array{period: string, matchdays: int, ended: bool, winners: string, saved: bool}>
     */
    public static function report(?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $first = Matchday::whereNotNull('season_id')->where('status', MatchdayStatus::Played)->whereNotNull('kickoff_at')->min('kickoff_at');
        if ($first === null) {
            return [];
        }

        $saved = collect(self::honours())->keyBy(fn (array $h) => self::periodKey($h['period']));
        $out = [];
        $period = self::periodAt(CarbonImmutable::parse((string) $first, config('app.timezone')));
        while ($period['start']->lessThanOrEqualTo($now)) {
            $matchdays = Matchday::whereNotNull('season_id')->where('status', MatchdayStatus::Played)
                ->where('kickoff_at', '>=', $period['start'])->where('kickoff_at', '<', $period['end'])->count();
            $names = User::whereIn('id', array_column(self::winners($period), 'user_id'))->get()
                ->map(fn (User $u) => (string) ($u->team_name ?: $u->name))->implode(', ');
            $points = self::winners($period)[0]['points'] ?? null;
            $out[] = [
                'period' => self::labels()[$period['trophy']].' · '.self::periodLabel($period),
                'matchdays' => $matchdays,
                'ended' => $period['end']->lessThanOrEqualTo($now),
                'winners' => $names === '' ? '–' : $names.' ('.$points.' pkt)',
                'saved' => $saved->has(self::periodKey($period)),
            ];
            $period = self::periodAt($period['end']);
        }

        return $out;
    }

    /**
     * Lata, w których ktoś zdobył pamiątkę „Najskuteczniejszy typer roku” (meta.period „year 2026”), dla danego gracza
     * albo wszystkich, rosnąco. Do gabloty (zamiast sezonów pokazujemy rok).
     *
     * @param  iterable<HallOfFameAward>  $awards
     * @return list<int>
     */
    public static function awardYears(iterable $awards): array
    {
        $years = [];
        foreach ($awards as $award) {
            if (preg_match('/^year (\d{4})$/', (string) ($award->meta['period'] ?? ''), $m)) {
                $years[] = (int) $m[1];
            }
        }
        $years = array_values(array_unique($years));
        sort($years);

        return $years;
    }

    /**
     * Ogłasza w aktualnościach zdobywców pamiątki „Najskuteczniejszy typer roku” (raz na rok i gracza), jak pory roku.
     *
     * @return int liczba nowych wpisów
     */
    public static function announceYear(): int
    {
        $announced = SystemEvent::where('category', 'trophies')->where('message', self::FEED_MESSAGE)->get()
            ->map(fn (SystemEvent $event) => ($event->params['key'] ?? '').'#'.($event->user_id ?? ''))->flip()->all();

        $count = 0;
        $awards = HallOfFameAward::with('user')->where('trophy', self::YEAR_TROPHY)->whereNotNull('user_id')->orderBy('id')->get();
        foreach ($awards as $award) {
            $key = (string) ($award->meta['period'] ?? '');
            $user = $award->user;
            if ($key === '' || ! $user instanceof User || isset($announced[$key.'#'.$award->user_id])) {
                continue;
            }
            SystemFeed::record('trophies', self::FEED_MESSAGE,
                ['team' => (string) ($user->team_name ?: $user->name), 'trophy' => __('Best tipster of the year'), 'period' => substr($key, 5), 'key' => $key],
                'team.show', ['user' => (int) $award->user_id], (int) $award->user_id);
            $announced[$key.'#'.$award->user_id] = true;
            $count++;
        }

        return $count;
    }

    /** Wpis w aktualnościach: „:team zdobywa trofeum :trophy (:period)”. */
    public const FEED_MESSAGE = ':team won the :trophy trophy (:period)';

    /**
     * Ogłasza w aktualnościach zdobywców pór roku, których jeszcze nie ogłoszono (po jednym wpisie na zdobywcę).
     *
     * @return int liczba nowych wpisów
     */
    public static function announce(): int
    {
        $announced = SystemEvent::where('category', 'trophies')->where('message', self::FEED_MESSAGE)->get()
            ->map(fn (SystemEvent $event) => ($event->params['key'] ?? '').'#'.($event->user_id ?? ''))->flip();

        $count = 0;
        foreach (array_reverse(self::honours()) as $honour) {
            foreach ($honour['winners'] as $winner) {
                $key = self::periodKey($honour['period']);
                if (isset($announced[$key.'#'.$winner['user_id']])) {
                    continue;
                }
                SystemFeed::record('trophies', self::FEED_MESSAGE,
                    ['team' => $winner['name'], 'trophy' => $honour['name'], 'period' => $honour['label'], 'key' => $key],
                    'team.show', ['user' => $winner['user_id']], $winner['user_id']);
                self::notifyWinner($winner, $honour, $key);
                $count++;
            }
        }

        return $count;
    }
}
