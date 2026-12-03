<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\News;
use App\Models\Season;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;

/**
 * Zapowiedź kolejki jako news (03.12.2026, moduł „Zapowiedzi kolejek”): gdy otwiera się typowanie najbliższej kolejki
 * (jak wpis na Facebooku, SocialAutoPost::openCandidate), strona sama publikuje news z meczem, datą, formą Lecha,
 * poprzednimi meczami z tym rywalem w grze, pytaniami kolejki i linkiem do typowania. Każda kolejka ma najwyżej jedną
 * zapowiedź (news.matchday_id + kind). Taki news łapie w Google frazy w rodzaju „typer Lech – Legia”.
 */
final class MatchPreview
{
    /** Ile ostatnich meczów Lecha pokazuje „forma”. */
    private const FORM = 5;

    /** Harmonogram (co 15 minut): publikuje zapowiedź, jeśli jej jeszcze nie ma. Zwraca liczbę nowych newsów. */
    public static function tick(): int
    {
        $season = Season::current();
        if (! Modules::enabled(Modules::MATCH_PREVIEWS) || ! $season) {
            return 0;
        }

        $matchday = SocialAutoPost::openCandidate($season);
        if (! $matchday || self::exists($matchday)) {
            return 0;
        }

        // Harmonogram nie ma żądania z językiem: news w głównym języku serwisu (jak strona dla gościa).
        $previous = App::getLocale();
        App::setLocale((string) (array_key_first(config('club.locales', [])) ?: 'pl'));

        try {
            self::publish($matchday);
        } catch (UniqueConstraintViolationException) {
            // Druga instancja harmonogramu zdążyła pierwsza.
            return 0;
        } finally {
            App::setLocale($previous);
        }

        return 1;
    }

    public static function exists(Matchday $matchday): bool
    {
        return News::where('matchday_id', $matchday->id)->where('kind', News::PREVIEW)->exists();
    }

    public static function publish(Matchday $matchday): News
    {
        $article = self::article($matchday);

        return News::create([
            'matchday_id' => $matchday->id,
            'kind' => News::PREVIEW,
            'title' => $article['title'],
            'body' => $article['body'],
            'published_at' => now(),
        ]);
    }

    /**
     * Tytuł i treść zapowiedzi (HTML z białej listy NewsHtml). Linki wewnętrzne są względne, więc zostają
     * zwykłymi linkami w tej samej karcie (bez nofollow).
     *
     * @return array{title: string, body: string}
     */
    public static function article(Matchday $matchday): array
    {
        $e = fn (string $text): string => e($text);
        $link = fn (string $route, string $label): string => '<a href="'.e(route($route, [], false)).'">'.e($label).'</a>';
        $fixture = $matchday->fixture;
        $competition = $matchday->competitionLabel();
        $date = $matchday->kickoff_at?->translatedFormat('l j F Y, H:i') ?? '';

        $title = (string) __('Predictor :fixture: preview of matchday :n', ['fixture' => $fixture, 'n' => $matchday->number]);
        $html = [];

        if ($image = self::image($matchday)) {
            $html[] = '<p><img src="'.e($image).'" alt="'.e($fixture).'" data-width="100" data-align="center"></p>';
        }

        $html[] = '<p>'.$e(__(':fixture:competition kicks off on :date. It is matchday :n of #LechTYPER and tipping is open until kick-off: tip the score after 90 minutes, pick your Lech players and answer the questions.', [
            'fixture' => $fixture, 'competition' => $competition ? ' ('.$competition.')' : '', 'date' => $date, 'n' => $matchday->number,
        ])).'</p>';

        $form = self::form($matchday);
        if ($form !== []) {
            $html[] = '<h2>'.$e(__('Lech form')).'</h2>';
            $html[] = '<ul>'.implode('', array_map(fn (string $line) => '<li>'.$e($line).'</li>', $form)).'</ul>';
        }

        $meetings = self::meetings($matchday);
        if ($meetings !== []) {
            $html[] = '<h2>'.$e(__('Previous meetings in #LechTYPER')).'</h2>';
            $html[] = '<ul>'.implode('', array_map(fn (string $line) => '<li>'.$e($line).'</li>', $meetings)).'</ul>';
        }

        $questions = self::questions($matchday);
        if ($questions !== []) {
            $html[] = '<h2>'.$e(__('Questions of the matchday')).'</h2>';
            $html[] = '<ul>'.implode('', array_map(fn (string $q) => '<li>'.$e($q).'</li>', $questions)).'</ul>';
        }

        $html[] = '<h2>'.$e(__('How to tip this match')).'</h2>';
        $html[] = '<p>'.$e(__('1 point for the outcome, 1 for the goal difference and 1 for the exact score, up to 3 points. Your Lech players add attack for goals and assists and defence for a clean sheet.')).'</p>';
        $html[] = '<p><strong>'.$link('tips', __('Make your tip')).'</strong> · '.$link('typer', __('Lech Poznań predictor')).' · '.$link('howto', __('Guide for beginners')).'</p>';

        return ['title' => $title, 'body' => NewsHtml::clean(implode("\n", $html))];
    }

    /**
     * Grafika „przed meczem” (OgImage::matchday) zapisana jako obrazek newsa: ten sam plik idzie na stronę
     * i do podglądu linku (og:image). Bez GD zapowiedź jest bez obrazka.
     */
    private static function image(Matchday $matchday): ?string
    {
        if (! Graphic::available()) {
            return null;
        }

        $path = 'news/zapowiedz-kolejka-'.$matchday->id.'.png';
        Storage::disk('public')->put($path, OgImage::matchday($matchday, 'post'));

        return asset('storage/'.$path);
    }

    /** @return array<int, string> ostatnie rozegrane mecze Lecha w grze, od najnowszego: „Lech Poznań – Legia 2:1” */
    private static function form(Matchday $matchday): array
    {
        return Matchday::where('status', MatchdayStatus::Played->value)
            ->whereNotNull('lech_goals')
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '<', $matchday->kickoff_at ?? now())
            ->orderByDesc('kickoff_at')
            ->limit(self::FORM)
            ->get()
            ->map(fn (Matchday $m) => $m->fixture.' '.MatchdaySummary::score($m))
            ->values()
            ->all();
    }

    /** @return array<int, string> wcześniejsze mecze z tym samym rywalem w grze (wszystkie sezony) */
    private static function meetings(Matchday $matchday): array
    {
        if (! filled($matchday->opponent)) {
            return [];
        }

        return Matchday::where('status', MatchdayStatus::Played->value)
            ->whereNotNull('lech_goals')
            ->where('opponent', $matchday->opponent)
            ->whereKeyNot($matchday->id)
            ->orderByDesc('kickoff_at')
            ->limit(5)
            ->get()
            ->map(fn (Matchday $m) => ($m->kickoff_at?->format('d.m.Y').' ').$m->fixture.' '.MatchdaySummary::score($m))
            ->values()
            ->all();
    }

    /** @return array<int, string> treść pytań kolejki bez powtórzeń (te same pytania bywają w kilku zestawach) */
    private static function questions(Matchday $matchday): array
    {
        return MatchdayQuestion::where('matchday_id', $matchday->id)
            ->where('voided', false)
            ->orderBy('position')
            ->pluck('text')
            ->map(fn ($text) => (string) $text)
            ->unique()
            ->values()
            ->all();
    }
}
