<?php

namespace App\Support;

use App\Models\News;
use App\Models\SeasonTeam;
use App\Models\TrophyIcon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Artykuł zapowiadający Niebieski proporzec (27.12.2026): zasady zabawy, jak rozpoznać posiadacza i mecz o proporzec,
 * oba trofea i gdzie śledzić wędrówkę. Szkic (bez daty publikacji) z panelu Moduły, z okładką rysowaną na serwerze
 * (złote koziołki z panelu Hall of Fame); obecny posiadacz i wagi losowania z chwili tworzenia szkicu.
 */
final class PennantArticle
{
    /** Tworzy szkic albo zwraca istniejący o tym samym tytule. */
    public static function draft(): News
    {
        $previous = App::getLocale();
        App::setLocale((string) (array_key_first(config('club.locales', [])) ?: 'pl'));
        try {
            $article = self::article();
            $existing = News::where('kind', News::UPDATES)->where('title', $article['title'])->first();
            if ($existing) {
                return $existing;
            }

            return News::create([
                'kind' => News::UPDATES,
                'user_id' => auth()->id(),
                'title' => $article['title'],
                'lead' => $article['lead'],
                'cover' => self::cover($article),
                'body' => $article['body'],
                'published_at' => null,
            ]);
        } finally {
            App::setLocale($previous);
        }
    }

    /** @return array{title: string, subtitle: string, holder: string, lead: string, body: string} */
    public static function article(): array
    {
        $state = Pennant::state();
        $holder = $state ? (string) SeasonTeam::find($state['holder_team_id'])?->name : '';
        $club = (string) config('club.short_name_genitive', 'Lecha');
        $weights = Pennant::weights();
        $league = max(1, (int) $weights['league']);
        [$cup, $european, $legends] = array_map(fn (int $w) => (int) round($w / $league), [$weights['cup'], $weights['european'], $weights['legends']]);
        $cups = match (true) {
            $cup === $european && $cup === $legends && $cup > 1 => 'Puchary i Liga Legend wypadają '.$cup.' razy częściej niż liga.',
            min($cup, $european, $legends) > 1 => 'Puchary i Liga Legend wypadają częściej niż liga.',
            default => '',
        };
        $url = route('pennant', absolute: false);

        $lead = 'W grze wędruje Niebieski proporzec, kibicowska fana w barwach '.$club.'. W każdej kolejce posiadacz broni go w jednym meczu, a kto go pokona, zabiera proporzec do siebie.'
            .($holder !== '' ? ' Teraz ma go '.$holder.'.' : '');

        $body = <<<HTML
<h2>Jak to działa</h2>
<ul>
<li>W każdej kolejce gra losuje jeden mecz posiadacza z drużyną prowadzoną przez innego gracza, nigdy z botem. Może to być liga, Puchar Polski, puchary europejskie albo Liga Legend. {$cups}</li>
<li>Wygrana albo remis to obrona. Porażka oddaje proporzec rywalowi. W pucharze, gdy o awansie decyduje czas oddania typu, proporzec bierze zwycięzca.</li>
<li>W Lidze Legend liczy się tylko mecz z rywalem tuż niżej w tabeli. Kto jest ostatni, gra o proporzec z liderem.</li>
<li>Gdy zmienia się kalendarz kolejki, mecz o proporzec jest losowany od nowa.</li>
<li>Proporzec nie wraca na start po sezonie: przechodzi do następnego razem z posiadaczem.</li>
<li>Jeśli posiadacz przestanie prowadzić drużynę, proporzec przechodzi bez meczu do wylosowanego rywala.</li>
</ul>
<h2>Jak go rozpoznać</h2>
<p>Posiadacz ma przy herbie falującą flagę w kratę i delikatną poświatę, a w tabeli wyróżniony wiersz ze znaczkiem „Proporzec”. Mecz o proporzec ma bladą kratę w tle, a na stronie głównej osobną kartę „Pojedynek o proporzec” obok Pojedynku kolejki.</p>
<h2>Dwa trofea</h2>
<ul>
<li><strong>Rekordzista Niebieskiego proporca</strong>: złote koziołki z szalikiem dla drużyny, która w sezonie trzymała proporzec przez najwięcej kolejek. Do końca sezonu to trofeum przechodnie, a wyświetlacz w podstawie pokazuje liczbę kolejek.</li>
<li><strong>Pamiątka posiadacza proporca</strong>: srebrne koziołki zostają w gablocie każdej drużyny, która choć raz miała proporzec. Wyświetlacz liczy dni z proporcem, także w przerwie między sezonami, więc obrona przed przerwą zimową to spory zysk.</li>
</ul>
<h2>Gdzie śledzić wędrówkę</h2>
<p>Na stronie <a href="{$url}">Niebieski proporzec</a> w menu „Więcej” jest obecny posiadacz, jego najbliższy mecz, wędrówka proporca kolejka po kolejce i zestawienie kolejek oraz dni wszystkich posiadaczy.</p>
HTML;

        return [
            'title' => 'Niebieski proporzec: obroń go albo odbierz',
            'subtitle' => 'Nowa zabawa w grze',
            'holder' => $holder,
            'lead' => $lead,
            'body' => $body,
        ];
    }

    /** @param  array{title: string, subtitle: string, holder: string, lead: string, body: string}  $article */
    private static function cover(array $article): ?string
    {
        if (! Graphic::available()) {
            return null;
        }
        try {
            $path = TrophyIcon::where('key', Pennant::TROPHY)->value('path');
            $icon = $path ? Storage::disk('public')->path((string) $path) : null;
            $png = OgImage::seasonTrophyCover(__('Blue pennant'), $article['subtitle'], 'Obroń go albo odbierz',
                $article['holder'] !== '' ? 'Teraz ma go '.$article['holder'] : '', '', $icon && is_file($icon) ? $icon : null);

            return NewsCover::fromPng($png, 'niebieski-proporzec');
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
