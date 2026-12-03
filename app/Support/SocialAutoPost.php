<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\MatchdayStatus;
use App\Models\Competition;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SocialPost;
use Illuminate\Support\Facades\App;

/**
 * Automatyczne wpisy na stronie gry na Facebooku (harmonogram co 5 minut, 02.12.2026):
 *  - „typowanie otwarte”: najbliższa kolejka z rywalem, do 7 dni przed meczem, z grafiką „przed meczem” (OgImage::matchday),
 *  - „po kolejce”: rozegrana kolejka z kompletem wyników w najwyższej lidze, z tabelą po kolejce (OgImage::table),
 *    tylko do 3 dni po meczu (po podłączeniu strony stare kolejki nie wyskakują hurtem).
 * Każdy wpis idzie raz na kolejkę (social_posts); nieudany można ponowić z panelu. Bez GD wpis idzie z samym linkiem.
 */
final class SocialAutoPost
{
    public static function tick(): int
    {
        $account = Facebook::account();
        $season = Season::current();
        if (! Facebook::configured() || ! $account || ! $season) {
            return 0;
        }

        // Harmonogram nie ma żądania z językiem: wpisy w głównym języku serwisu (jak strona dla gościa).
        $previous = App::getLocale();
        App::setLocale((string) (array_key_first(config('club.locales', [])) ?: 'pl'));

        try {
            return self::run($account->auto_open, $account->auto_results, $season);
        } finally {
            App::setLocale($previous);
        }
    }

    private static function run(bool $autoOpen, bool $autoResults, Season $season): int
    {
        $sent = 0;

        if ($autoOpen && ($matchday = self::openCandidate($season)) && ! self::posted(SocialPost::OPEN, $matchday)) {
            $sent += (int) (self::open($matchday)->status === SocialPost::PUBLISHED);
        }

        // Po rozliczeniu kolejki: seria wpisów (SocialRecap) zamiast jednego wpisu z tabelą; kolejka, dla której
        // poszedł jeszcze stary wpis z tabelą, nie dostaje serii.
        if ($autoResults && ($matchday = self::resultsCandidate($season)) && ! self::posted(SocialPost::RESULTS, $matchday) && ! SocialRecap::planned($matchday)) {
            SocialRecap::plan($matchday);
        }

        return $sent;
    }

    /** Najbliższa kolejka, na którą da się już typować (jak push „typowanie otwarte”). */
    public static function openCandidate(Season $season): ?Matchday
    {
        $next = Matchday::where('season_id', $season->id)
            ->where('status', MatchdayStatus::Planned->value)
            ->where('is_draft', false)
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '>', now())
            ->orderBy('kickoff_at')
            ->first();

        return $next && filled($next->opponent) && $next->kickoff_at->lte(now()->addDays(Push::OPEN_DAYS)) ? $next : null;
    }

    /** Ostatnia rozegrana kolejka z kompletem wyników w najwyższej lidze, nie starsza niż 3 dni. */
    public static function resultsCandidate(Season $season): ?Matchday
    {
        $last = Matchday::where('season_id', $season->id)
            ->where('status', MatchdayStatus::Played->value)
            ->whereNotNull('lech_goals')
            ->orderByDesc('number')
            ->first();
        $league = self::topLeague($season);

        if (! $last || ! $league || ($last->kickoff_at && $last->kickoff_at->lt(now()->subDays(3)))) {
            return null;
        }

        $fixtures = Fixture::where('competition_id', $league->id)->where('round', $last->number);

        return (clone $fixtures)->exists() && ! (clone $fixtures)->whereNull('home_goals')->exists() ? $last : null;
    }

    /** Czy wpis tego rodzaju o tej kolejce już wyszedł. */
    public static function posted(string $kind, Matchday $matchday): bool
    {
        return SocialPost::where('provider', Facebook::PROVIDER)->where('kind', $kind)->where('matchday_id', $matchday->id)
            ->where('status', SocialPost::PUBLISHED)->exists();
    }

    public static function openMessage(Matchday $matchday): string
    {
        return __('Matchday :number: tipping is open!', ['number' => $matchday->number])."\n"
            .$matchday->fixture.', '.($matchday->kickoff_at?->translatedFormat('l j.m, H:i') ?? '')."\n\n"
            .__('Make your tip before kickoff.').self::hashtag();
    }

    public static function resultsMessage(Matchday $matchday): string
    {
        $score = $matchday->is_home
            ? 'Lech Poznań '.$matchday->lech_goals.':'.$matchday->opponent_goals.' '.$matchday->opponent
            : $matchday->opponent.' '.$matchday->opponent_goals.':'.$matchday->lech_goals.' Lech Poznań';
        $league = self::topLeague(self::season($matchday));

        return __('Matchday :number settled!', ['number' => $matchday->number])."\n".$score."\n\n"
            .__('The :league table after the matchday is below. Check your points and the other leagues.', ['league' => $league?->name ?: $league?->type->label() ?? ''])
            .self::hashtag();
    }

    public static function open(Matchday $matchday, ?int $userId = null): SocialPost
    {
        $png = Graphic::available() ? OgImage::matchday($matchday, 'post') : null;

        return Facebook::publish(self::openMessage($matchday), $png, route('tips'), SocialPost::OPEN, $matchday->id, $userId);
    }

    public static function results(Matchday $matchday, ?int $userId = null): SocialPost
    {
        $league = self::topLeague(self::season($matchday));
        $png = $league && Graphic::available() ? OgImage::table($league, $matchday->number) : null;
        $link = $league ? route('results', ['season_slug' => 'sezon-'.self::season($matchday)?->number, 'competition_slug' => $league->slug(), 'round_slug' => 'kolejka-'.$matchday->number]) : route('results');

        return Facebook::publish(self::resultsMessage($matchday), $png, $link, SocialPost::RESULTS, $matchday->id, $userId);
    }

    /** Najwyższa liga sezonu (Ekstraklasa gry). */
    public static function topLeague(?Season $season): ?Competition
    {
        return $season ? Competition::where('season_id', $season->id)->where('type', CompetitionType::League->value)
            ->whereNotNull('tier')->orderBy('tier')->first() : null;
    }

    private static function season(Matchday $matchday): ?Season
    {
        return Season::find($matchday->season_id);
    }

    private static function hashtag(): string
    {
        return filled(config('club.hashtag')) ? "\n#".config('club.hashtag') : '';
    }
}
