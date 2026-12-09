<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Models\Bot;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\Tip;
use Illuminate\Support\Facades\Cache;

/**
 * Liczby do grafik promocyjnych (Promocja → Grafiki promocyjne, 09.12.2026): gracze, boty, rozgrywki sezonu,
 * pojedynki w jednej kolejce, porażki z botami w sezonie, najczęstszy typ i najbliższy mecz.
 * Pamięć na 10 minut (strona grafik i galeria wczytują je kilka razy z rzędu).
 */
final class PromoStats
{
    /**
     * @return array{players: int, bots: int, tips: int, season: int|null, competitions: int, played: int, matchdays: int,
     *     duels: int, bot_wins: int, last_rag: array{team: string, bot: string, score: string, competition: string}|null,
     *     popular: string|null, next: Matchday|null, last: Matchday|null, sample: list<array{home: string, away: string, score: string, competition: string}>}
     */
    public static function all(): array
    {
        $season = Season::current() ?? Season::orderByDesc('number')->first();

        /** @var array{players: int, bots: int, tips: int, season: int|null, competitions: int, played: int, matchdays: int, duels: int, bot_wins: int, last_rag: array{team: string, bot: string, score: string, competition: string}|null, popular: string|null, sample: list<array{home: string, away: string, score: string, competition: string}>, last_id: int|null} $numbers */
        $numbers = Cache::remember('promo:stats:'.($season->id ?? 0), 600, function () use ($season): array {
            $matchdays = $season ? Matchday::where('season_id', $season->id)->orderBy('number')->get() : collect();
            $played = $matchdays->filter(fn (Matchday $m) => $m->status === MatchdayStatus::Played)->values();
            $competitionIds = $season ? Competition::where('season_id', $season->id)->pluck('id') : collect();

            // Porażki ludzi z botami w sezonie i ostatnia z nich (do grafiki „Pokonasz bota?”).
            $botWins = 0;
            $lastRag = null;
            foreach ($played as $matchday) {
                $rags = MatchdaySummary::wetRags($matchday);
                $botWins += count($rags);
                $lastRag = $rags[0] ?? $lastRag;
            }

            // Pojedynki jednej kolejki: najwięcej z rozegranych (wszystkie rozgrywki naraz).
            $duels = 0;
            foreach ($played as $matchday) {
                $duels = max($duels, Fixture::whereIn('competition_id', $competitionIds)->where('round', $matchday->number)->count());
            }

            $last = $played->last();
            $popular = null;
            if ($last instanceof Matchday) {
                $top = Tip::where('matchday_id', $last->id)->selectRaw('lech_goals, opponent_goals, count(*) as n')
                    ->groupBy('lech_goals', 'opponent_goals')->orderByDesc('n')->first();
                $popular = $top ? $last->orderScore((int) $top->lech_goals, (int) $top->opponent_goals) : null;
            }

            // Kilka rozegranych pojedynków ostatniej kolejki do grafiki studia (najwyższe rozgrywki najpierw).
            $sample = [];
            if ($last instanceof Matchday) {
                $fixtures = Fixture::whereIn('competition_id', $competitionIds)->where('round', $last->number)
                    ->whereNotNull('home_goals')->whereNotNull('away_goals')
                    ->with(['competition', 'home.seasonTeam.user:id,name,team_name', 'home.seasonTeam.bot:id,name', 'away.seasonTeam.user:id,name,team_name', 'away.seasonTeam.bot:id,name'])
                    ->get()
                    ->filter(fn (Fixture $f) => $f->home !== null && $f->away !== null)
                    ->sortBy(fn (Fixture $f) => CompetitionColors::rank($f->competition instanceof Competition ? CompetitionColors::keyOf($f->competition) : ''))
                    ->take(5);
                foreach ($fixtures as $fixture) {
                    $sample[] = [
                        'home' => self::teamName($fixture->home),
                        'away' => self::teamName($fixture->away),
                        'score' => $fixture->home_goals.':'.$fixture->away_goals,
                        'competition' => $fixture->competition instanceof Competition ? CompetitionColors::keyOf($fixture->competition) : 'league_1',
                    ];
                }
            }

            return [
                'players' => Players::eligible()->count(),
                'bots' => Bot::count(),
                'tips' => Tip::count(),
                'season' => $season?->number,
                'competitions' => $competitionIds->count(),
                'played' => $played->count(),
                'matchdays' => $matchdays->count(),
                'duels' => $duels,
                'bot_wins' => $botWins,
                'last_rag' => $lastRag,
                'popular' => $popular,
                'sample' => $sample,
                'last_id' => $last?->id,
            ];
        });

        $next = $season ? Matchday::where('season_id', $season->id)->where('status', '!=', MatchdayStatus::Played->value)
            ->whereNotNull('kickoff_at')->where('kickoff_at', '>', now())->orderBy('kickoff_at')->first() : null;
        $last = $numbers['last_id'] !== null ? Matchday::find($numbers['last_id']) : null;

        $numbers['next'] = $next instanceof Matchday ? $next : null;
        $numbers['last'] = $last instanceof Matchday ? $last : null;
        unset($numbers['last_id']);

        return $numbers;
    }

    /** Nazwa zespołu uczestnika pojedynku (gracza albo bota). */
    private static function teamName(mixed $entry): string
    {
        return $entry instanceof CompetitionEntry && $entry->seasonTeam instanceof SeasonTeam ? $entry->seasonTeam->name : '';
    }
}
