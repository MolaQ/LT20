<?php

namespace App\Support;

use App\Models\Matchday;
use App\Models\News;
use App\Models\Season;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;

/**
 * Podsumowanie kolejki jako news (03.12.2026, moduł „Podsumowania kolejek”): gdy kolejka jest rozliczona i najwyższa
 * liga ma komplet wyników (jak wpis „po kolejce” na Facebooku, SocialAutoPost::resultsCandidate), strona sama publikuje
 * artykuł z MatchdaySummary::article (wynik, typy kibiców, pytania, najlepsi, mokre szmaty, wyścig o nagrody)
 * z grafiką tabeli na górze. Raz na kolejkę (news.matchday_id + kind). Szkic z panelu (Promocja → Podsumowanie
 * kolejki) dalej działa niezależnie, bo nie ma rodzaju.
 */
final class MatchRecap
{
    /** Harmonogram (co 15 minut): publikuje podsumowanie, jeśli jeszcze go nie ma. Zwraca liczbę nowych newsów. */
    public static function tick(): int
    {
        $season = Season::current();
        if (! Modules::enabled(Modules::MATCH_RECAPS) || ! $season) {
            return 0;
        }

        $matchday = SocialAutoPost::resultsCandidate($season);
        if (! $matchday || self::exists($matchday)) {
            return 0;
        }

        // Harmonogram nie ma żądania z językiem: news w głównym języku serwisu (jak strona dla gościa).
        $previous = App::getLocale();
        App::setLocale((string) (array_key_first(config('club.locales', [])) ?: 'pl'));

        try {
            self::publish($matchday);
        } catch (UniqueConstraintViolationException) {
            return 0;
        } finally {
            App::setLocale($previous);
        }

        return 1;
    }

    public static function exists(Matchday $matchday): bool
    {
        return News::where('matchday_id', $matchday->id)->where('kind', News::RECAP)->exists();
    }

    public static function publish(Matchday $matchday): News
    {
        $article = MatchdaySummary::article($matchday);
        $image = self::image($matchday);
        $body = $image
            ? NewsHtml::clean('<p><img src="'.e($image).'" alt="'.e($article['title']).'" data-width="100" data-align="center"></p>'."\n".$article['body'])
            : $article['body'];

        return News::create([
            'matchday_id' => $matchday->id,
            'kind' => News::RECAP,
            'title' => $article['title'],
            'body' => $body,
            'published_at' => now(),
        ]);
    }

    /** Tabela najwyższej ligi po kolejce (OgImage::table) jako obrazek newsa i podgląd linku. Bez GD bez obrazka. */
    private static function image(Matchday $matchday): ?string
    {
        $league = SocialAutoPost::topLeague(Season::find($matchday->season_id));
        if (! $league || ! Graphic::available()) {
            return null;
        }

        $path = 'news/podsumowanie-kolejka-'.$matchday->id.'.png';
        Storage::disk('public')->put($path, OgImage::table($league, $matchday->number));

        return asset('storage/'.$path);
    }
}
