<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Models\Competition;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\Season;
use Illuminate\Support\Facades\DB;

/**
 * Galeria grafik w panelu (03.12.2026, od 24.12.2026 katalog z opisami i wyszukiwarką): strony serwisu z grafikami do udostępnienia ([data-share-target]).
 * Panel otwiera je po kolei w ukrytej ramce, robi miniatury tym samym kodem co przycisk udostępniania
 * (window.shareCapture z resources/js/share-image.js) i pozwala każdą grafikę zaplanować albo opublikować.
 */
final class SocialGallery
{
    /**
     * Katalog do galerii (24.12.2026): źródła z opisem i słowami do szukania jeszcze przed wczytaniem grafik
     * (rywal Lecha z bieżącej kolejki, nazwy drużyn graczy w rozgrywkach), żeby po nazwie klubu, rywala
     * albo rodzaju grafiki od razu było widać, którą stronę wczytać.
     *
     * @return list<array{key: string, group: string, label: string, description: string, url: string, keywords: string, lazy?: bool}>
     */
    public static function catalog(): array
    {
        $opponents = collect([XQueue::nextMatchday(), XQueue::summaryMatchday()])->filter()
            ->map(fn (Matchday $m) => trim(__('Matchday :n', ['n' => $m->number]).' '.$m->opponent))->unique()->implode(' ');

        // Nazwy drużyn graczy (bez botów) po rozgrywkach: jedno zapytanie na cały sezon.
        $teams = [];
        if ($season = Season::current()) {
            DB::table('competition_entries')
                ->join('competitions', 'competitions.id', '=', 'competition_entries.competition_id')
                ->join('season_teams', 'season_teams.id', '=', 'competition_entries.season_team_id')
                ->join('users', 'users.id', '=', 'season_teams.user_id')
                ->where('competitions.season_id', $season->id)
                ->get(['competition_entries.competition_id', 'users.team_name', 'users.name'])
                ->each(function (object $row) use (&$teams) {
                    $teams[(int) $row->competition_id][] = (string) ($row->team_name ?: $row->name);
                });
        }

        return array_map(function (array $source) use ($opponents, $teams) {
            $words = match ($source['key']) {
                'matchday-graphics', 'summary', 'home' => $opponents,
                default => '',
            };
            if (preg_match('/^competition-(\d+)/', $source['key'], $m)) {
                $words = implode(' ', array_unique($teams[(int) $m[1]] ?? []));
            }

            return $source + ['keywords' => trim($source['group'].' '.$words)];
        }, self::sources());
    }

    /** @return list<array{key: string, group: string, label: string, description: string, url: string, lazy?: bool}> */
    public static function sources(): array
    {
        $sources = [
            // Klucz (key) jest stały między kolejkami: po nim kolejka publikacji na X (App\Support\XQueue) znajduje stronę grafiki.
            ['key' => 'matchday-graphics', 'group' => __('Matchday'), 'label' => __('Matchday graphics'), 'description' => __('Before the match: preview, matchday change, countdown, questions, how the fans tip, top games, final stretch, top tipster.'), 'url' => route('dashboard.matchday-graphics')],
            ['key' => 'summary', 'group' => __('Matchday'), 'label' => __('Matchday summary'), 'description' => __('After the match: summary, badges, race for the awards, friendly results, fans vs reality, answers, wet rags, cup round of 16.'), 'url' => route('dashboard.matchday-summary')],
            ['key' => 'home', 'group' => __('Matchday'), 'label' => __('Home page'), 'description' => __('Graphics from the home page: current matchday, tables and the game in numbers.'), 'url' => route('home')],
            ['key' => 'awards', 'group' => __('Awards'), 'label' => __('Race for the awards'), 'description' => __('Live race for MVP, Golden Ball, Golden Boot, Golden Gloves and top scorers.'), 'url' => route('awards')],
            // Grafiki zawodników (App\Support\PlayerGraphics): zestawy z jednego wczytania strony, własne parametry na stronie grafik.
            ['key' => 'players-matchday', 'group' => __('Footballers'), 'label' => __('Stars of the matchday'), 'description' => __('Best Lech footballers of the last matchday by position and the teams that fielded them.'), 'url' => route('dashboard.player-graphics', ['pack' => 'matchday'])],
            ['key' => 'players-season', 'group' => __('Footballers'), 'label' => __('Season rankings'), 'description' => __('Lech footballer rankings for the whole season by position.'), 'url' => route('dashboard.player-graphics', ['pack' => 'season'])],
            ['key' => 'players-all', 'group' => __('Footballers'), 'label' => __('All-time rankings'), 'description' => __('Lech footballer rankings across all seasons of the game.'), 'url' => route('dashboard.player-graphics', ['pack' => 'all'])],
            // Grafiki promocyjne gry (09.12.2026) w formacie posta 4:5; inne formaty na stronie grafik.
            ['key' => 'promo', 'group' => __('Game promotion'), 'label' => __('Promo graphics'), 'description' => __('Graphics that advertise the game to new fans: season start, how to play, friendlies, live studio, carousel.'), 'url' => route('dashboard.promo-graphics')],
        ];

        $season = Season::current();
        if ($season) {
            // Wyniki i tabele każdych rozgrywek sezonu po ostatniej rozegranej kolejce.
            // Ligi podwórkowe na końcu, we własnej grupie wczytywanej dopiero po jej wybraniu (lazy): jest ich wiele.
            $competitions = Competition::where('season_id', $season->id)->orderBy('type')->orderBy('tier')->orderBy('division')->orderBy('id')->get()
                ->sortBy(fn (Competition $c) => $c->isBackyard() ? 1 : 0)->values();

            foreach ($competitions as $competition) {
                $round = max(1, (int) Fixture::where('competition_id', $competition->id)->whereNotNull('home_goals')->max('round'));
                $backyard = $competition->isBackyard();
                $label = $backyard ? Backyard::name($competition->division) : ($competition->name ?: $competition->type->label());
                $league = $backyard || in_array($competition->type, [CompetitionType::League, CompetitionType::Swiss, CompetitionType::Legends], true);
                $source = [
                    'key' => 'competition-'.$competition->id,
                    // Grupy: ligi (z Ligą Legend), puchary (krajowy i europejskie) i ligi podwórkowe.
                    'group' => match (true) {
                        $backyard => __('Backyard leagues'),
                        in_array($competition->type, [CompetitionType::League, CompetitionType::Swiss, CompetitionType::Legends], true) => __('Leagues'),
                        default => __('Cups'),
                    },
                    'label' => $label,
                    'description' => $league
                        ? __(':competition: results and table after matchday :round.', ['competition' => $label, 'round' => $round])
                        : __(':competition: results of round :round.', ['competition' => $label, 'round' => $round]),
                    'url' => route('results', ['season_slug' => 'sezon-'.$season->number, 'competition_slug' => $competition->slug(), 'round_slug' => 'kolejka-'.$round]),
                ];
                if ($backyard) {
                    $source['lazy'] = true;
                }
                $sources[] = $source;

                // Puchary (krajowy i europejskie, 15.12.2026): pary następnej rundy, gdy są już rozlosowane, osobną stroną
                // (herby w parach, więc na X oznaczają się gracze ze zweryfikowanym kontem).
                if (! $backyard && ! in_array($competition->type, [CompetitionType::League, CompetitionType::Swiss, CompetitionType::Legends], true)) {
                    $next = (int) Fixture::where('competition_id', $competition->id)->where('round', '>', $round)->whereNull('home_goals')
                        ->whereNotNull('home_entry_id')->whereNotNull('away_entry_id')->min('round');
                    if ($next > 0) {
                        $sources[] = [
                            'key' => 'competition-'.$competition->id.'-next',
                            'group' => __('Cups'),
                            'label' => __(':competition: next round pairs', ['competition' => $source['label']]),
                            'description' => __('Draw for round :round with team crests: players with a verified X account are tagged.', ['round' => $next]),
                            'url' => route('results', ['season_slug' => 'sezon-'.$season->number, 'competition_slug' => $competition->slug(), 'round_slug' => 'kolejka-'.$next]),
                        ];
                    }
                }
            }
        }

        return $sources;
    }
}
