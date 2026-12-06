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

    /**
     * Liczby do graficznej części podsumowania (partials/recap-stats): wynik, typy kibiców, najczęstsze wyniki, pytania
     * i najlepsi strzelcy. Liczone z danych kolejki przy wyświetlaniu, więc działają też w starych podsumowaniach.
     * Kwadrans w pamięci podręcznej: strona główna pokazuje kilka kart naraz.
     *
     * @return array{home: string, away: string, home_goals: int, away_goals: int, result: string, tips: int, exact: int, outcome: int, split: array{lech: int, draw: int, opponent: int}, scores: list<array{score: string, count: int, percent: int, hit: bool}>, questions: list<array{text: string, correct: bool, right: int}>, scorers: list<array{name: string, goals: int}>}|null
     */
    public static function stats(Matchday $matchday): ?array
    {
        if ($matchday->lech_goals === null || $matchday->opponent_goals === null) {
            return null;
        }

        return cache()->remember('recap-stats-'.$matchday->id.'-'.app()->getLocale(), 900, function () use ($matchday): array {
            $tips = MatchdayInsights::tips($matchday);
            $count = max(1, $tips['count']);
            $club = (string) config('club.name');
            $opponent = (string) $matchday->opponent;
            [$home, $away] = $matchday->is_home ? [$club, $opponent] : [$opponent, $club];
            $lech = (int) $matchday->lech_goals;
            $rival = (int) $matchday->opponent_goals;
            $lechShare = (int) round($tips['lech'] * 100 / $count);
            $drawShare = (int) round($tips['draw'] * 100 / $count);

            // Pytania ze wszystkich zestawów, bez powtórek (ten sam tekst w kilku rozgrywkach), tylko rozstrzygnięte.
            $questions = [];
            foreach (MatchdayGraphics::questions($matchday) as $set) {
                foreach ($set as $q) {
                    if ($q['correct'] === null || $q['yes'] === null || isset($questions[$q['text']])) {
                        continue;
                    }
                    $questions[$q['text']] = ['text' => $q['text'], 'correct' => $q['correct'], 'right' => $q['correct'] ? $q['yes'] : 100 - $q['yes']];
                }
            }

            return [
                'home' => $home,
                'away' => $away,
                'home_goals' => $matchday->is_home ? $lech : $rival,
                'away_goals' => $matchday->is_home ? $rival : $lech,
                'result' => $lech > $rival ? 'win' : ($lech === $rival ? 'draw' : 'loss'),
                'tips' => (int) $tips['count'],
                'exact' => (int) $tips['exact_count'],
                'outcome' => (int) $tips['outcome'],
                'split' => ['lech' => $lechShare, 'draw' => $drawShare, 'opponent' => $tips['count'] > 0 ? max(0, 100 - $lechShare - $drawShare) : 0],
                'scores' => MatchdaySummary::scores($matchday),
                'questions' => array_values($questions),
                'scorers' => array_slice(MatchdayGraphics::scorers($matchday), 0, 5),
            ];
        });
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
