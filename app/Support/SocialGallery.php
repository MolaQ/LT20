<?php

namespace App\Support;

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
    /** @return list<array{label: string, url: string}> */
    public static function sources(): array
    {
        $sources = [
            ['label' => __('Home page'), 'url' => route('home')],
            ['label' => __('Matchday graphics'), 'url' => route('dashboard.matchday-graphics')],
            ['label' => __('Race for the awards'), 'url' => route('awards')],
        ];

        $season = Season::current();
        if ($season) {
            // Wyniki i tabele każdych rozgrywek sezonu po ostatniej rozegranej kolejce (bez lig podwórkowych: jest ich wiele).
            $competitions = Competition::where('season_id', $season->id)->orderBy('id')->get()
                ->reject(fn (Competition $c) => $c->isBackyard());

            foreach ($competitions as $competition) {
                $round = max(1, (int) Fixture::where('competition_id', $competition->id)->whereNotNull('home_goals')->max('round'));
                $sources[] = [
                    'label' => $competition->name ?: $competition->type->label(),
                    'url' => route('results', ['season_slug' => 'sezon-'.$season->number, 'competition_slug' => $competition->slug(), 'round_slug' => 'kolejka-'.$round]),
                ];
            }
        }

        return $sources;
    }
}
