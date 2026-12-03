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
    /** @return list<array{group: string, label: string, url: string}> */
    public static function sources(): array
    {
        $sources = [
            ['group' => __('Matchday'), 'label' => __('Matchday graphics'), 'url' => route('dashboard.matchday-graphics')],
            ['group' => __('Matchday'), 'label' => __('Home page'), 'url' => route('home')],
            ['group' => __('Awards'), 'label' => __('Race for the awards'), 'url' => route('awards')],
        ];

        $season = Season::current();
        if ($season) {
            // Wyniki i tabele każdych rozgrywek sezonu po ostatniej rozegranej kolejce (bez lig podwórkowych: jest ich wiele).
            $competitions = Competition::where('season_id', $season->id)->orderBy('type')->orderBy('tier')->orderBy('id')->get()
                ->reject(fn (Competition $c) => $c->isBackyard());

            foreach ($competitions as $competition) {
                $round = max(1, (int) Fixture::where('competition_id', $competition->id)->whereNotNull('home_goals')->max('round'));
                $sources[] = [
                    // Grupy: ligi (z Ligą Legend i podwórkową) albo puchary (krajowy i europejskie).
                    'group' => in_array($competition->type, [CompetitionType::League, CompetitionType::Swiss, CompetitionType::Legends], true) ? __('Leagues') : __('Cups'),
                    'label' => $competition->name ?: $competition->type->label(),
                    'url' => route('results', ['season_slug' => 'sezon-'.$season->number, 'competition_slug' => $competition->slug(), 'round_slug' => 'kolejka-'.$round]),
                ];
            }
        }

        return $sources;
    }
}
