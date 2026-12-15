<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Models\Competition;
use App\Models\Fixture;
use App\Models\Season;

/**
 * Galeria grafik w panelu Facebooka (03.12.2026): strony serwisu z grafikami do udostępnienia ([data-share-target]).
 * Panel otwiera je po kolei w ukrytej ramce, robi miniatury tym samym kodem co przycisk udostępniania
 * (window.shareCapture z resources/js/share-image.js) i pozwala każdą grafikę zaplanować albo opublikować.
 */
final class SocialGallery
{
    /** @return list<array{key: string, group: string, label: string, url: string, lazy?: bool}> */
    public static function sources(): array
    {
        $sources = [
            // Klucz (key) jest stały między kolejkami: po nim kolejka publikacji na X (App\Support\XQueue) znajduje stronę grafiki.
            ['key' => 'matchday-graphics', 'group' => __('Matchday'), 'label' => __('Matchday graphics'), 'url' => route('dashboard.matchday-graphics')],
            ['key' => 'summary', 'group' => __('Matchday'), 'label' => __('Matchday summary'), 'url' => route('dashboard.matchday-summary')],
            ['key' => 'home', 'group' => __('Matchday'), 'label' => __('Home page'), 'url' => route('home')],
            ['key' => 'awards', 'group' => __('Awards'), 'label' => __('Race for the awards'), 'url' => route('awards')],
            // Grafiki zawodników (App\Support\PlayerGraphics): zestawy z jednego wczytania strony, własne parametry na stronie grafik.
            ['key' => 'players-matchday', 'group' => __('Footballers'), 'label' => __('Stars of the matchday'), 'url' => route('dashboard.player-graphics', ['pack' => 'matchday'])],
            ['key' => 'players-season', 'group' => __('Footballers'), 'label' => __('Season rankings'), 'url' => route('dashboard.player-graphics', ['pack' => 'season'])],
            ['key' => 'players-all', 'group' => __('Footballers'), 'label' => __('All-time rankings'), 'url' => route('dashboard.player-graphics', ['pack' => 'all'])],
            // Grafiki promocyjne gry (09.12.2026) w formacie posta 4:5; inne formaty na stronie grafik.
            ['key' => 'promo', 'group' => __('Game promotion'), 'label' => __('Promo graphics'), 'url' => route('dashboard.promo-graphics')],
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
                $source = [
                    'key' => 'competition-'.$competition->id,
                    // Grupy: ligi (z Ligą Legend), puchary (krajowy i europejskie) i ligi podwórkowe.
                    'group' => match (true) {
                        $backyard => __('Backyard leagues'),
                        in_array($competition->type, [CompetitionType::League, CompetitionType::Swiss, CompetitionType::Legends], true) => __('Leagues'),
                        default => __('Cups'),
                    },
                    'label' => $backyard ? Backyard::name($competition->division) : ($competition->name ?: $competition->type->label()),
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
                            'url' => route('results', ['season_slug' => 'sezon-'.$season->number, 'competition_slug' => $competition->slug(), 'round_slug' => 'kolejka-'.$next]),
                        ];
                    }
                }
            }
        }

        return $sources;
    }
}
