<?php

namespace App\Support;

use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\DesignatedPlayer;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\TeamScore;
use App\Models\Tip;

/**
 * Kontrola poprawności rozliczonej kolejki (22.12.2026): czyta zapisane dane i sprawdza, czy zgadzają się ze sobą
 * i z regulaminem. Niczego nie zmienia. Uruchamia ją RecalcSteps po każdym przeliczeniu, a wynik pokazuje AdminAlerts.
 */
final class MatchdayCheck
{
    /**
     * Niezgodności: rodzaj => liczba (pusta tablica = wszystko się zgadza).
     *
     * @return array<string, int>
     */
    public static function issues(Matchday $matchday): array
    {
        $issues = array_fill_keys(['unsettled', 'score', 'winner', 'advance', 'tips', 'players'], 0);

        $competitions = Competition::where('season_id', $matchday->season_id)->get()->keyBy('id');
        $entries = CompetitionEntry::whereIn('competition_id', $competitions->keys())->get(['id', 'season_team_id', 'eliminated_round'])->keyBy('id');
        $scores = TeamScore::where('matchday_id', $matchday->id)->get();
        $scoreOf = $scores->keyBy(fn (TeamScore $s) => $s->season_team_id.':'.$s->score_set->value);

        // Miejsca następnej rundy: rozgrywki:miejsce => zespół (puchary).
        $nextSeats = [];
        $nextRound = Fixture::whereIn('competition_id', $competitions->keys())->where('round', $matchday->number + 1)->get();
        foreach ($nextRound as $next) {
            if ($next->away_seat !== null) {
                $nextSeats[$next->competition_id.':'.$next->away_seat] ??= $next->away_entry_id ?? 0;
            }
        }
        foreach ($nextRound as $next) {
            $nextSeats[$next->competition_id.':'.$next->home_seat] = $next->home_entry_id ?? 0;
        }

        foreach (Fixture::whereIn('competition_id', $competitions->keys())->where('round', $matchday->number)->whereNotNull('home_entry_id')->get() as $fixture) {
            $bye = $fixture->isBye();
            if ($fixture->away_entry_id === null && ! $bye) {
                continue; // puchar: rywal jeszcze nieznany
            }
            if ($fixture->home_goals === null || $fixture->away_goals === null) {
                $issues['unsettled']++;

                continue;
            }

            $type = $competitions[$fixture->competition_id]->type;
            $set = $type->scoreSet()->value;
            $home = $scoreOf->get(($entries[$fixture->home_entry_id]->season_team_id ?? 0).':'.$set);
            $away = $bye ? null : $scoreOf->get(($entries[$fixture->away_entry_id]->season_team_id ?? 0).':'.$set);

            // Bramki z zapisanych dorobków.
            $homeGoals = $bye ? (int) $home?->offense : max(0, (int) $home?->offense + (int) $away?->own_goals - (int) $away?->defense_bonus);
            $awayGoals = max(0, ($bye ? (int) $matchday->lech_goals : (int) $away?->offense) + (int) $home?->own_goals - (int) $home?->defense_bonus);
            if ([$homeGoals, $awayGoals] !== [(int) $fixture->home_goals, (int) $fixture->away_goals]) {
                $issues['score']++;
            }

            $knockout = $type->decidedByTime($matchday->number);
            $draw = (int) $fixture->home_goals === (int) $fixture->away_goals;
            $better = $fixture->home_goals > $fixture->away_goals ? $fixture->home_entry_id : $fixture->away_entry_id;
            $winnerOk = match (true) {
                ! $draw => $fixture->winner_entry_id === $better,
                $knockout => in_array($fixture->winner_entry_id, [$fixture->home_entry_id, $fixture->away_entry_id], true),
                default => $fixture->winner_entry_id === null,
            };
            if (! $winnerOk) {
                $issues['winner']++;

                continue;
            }

            // Puchary: zwycięzca czeka w następnej rundzie, a przegrany odpadł w tej.
            if ($knockout) {
                $seat = $fixture->competition_id.':'.min($fixture->home_seat, $fixture->away_seat);
                $loser = $fixture->winner_entry_id === $fixture->home_entry_id ? $fixture->away_entry_id : $fixture->home_entry_id;
                $placed = ! isset($nextSeats[$seat]) || $nextSeats[$seat] === $fixture->winner_entry_id;
                if (! $placed || ($entries[$loser]->eliminated_round ?? null) !== $matchday->number) {
                    $issues['advance']++;
                }
            }
        }

        // Punkty za typ: zapisany typ zgadza się z typem gracza i wynikiem meczu.
        $tips = Tip::where('matchday_id', $matchday->id)->get()->keyBy('user_id');
        foreach ($scores as $score) {
            $points = $score->has_tip
                ? Scoring::tip((int) $score->tip_lech, (int) $score->tip_opponent, (int) $matchday->lech_goals, (int) $matchday->opponent_goals)['points']
                : 0;
            $tip = $score->user_id !== null ? $tips->get($score->user_id) : null;
            $sameTip = $score->user_id === null
                || ($tip === null ? ! $score->has_tip : $tip->lech_goals === $score->tip_lech && $tip->opponent_goals === $score->tip_opponent);
            if (! $sameTip || (int) $score->tip_points !== $points || (int) $score->offense !== $points + (int) $score->offense_bonus) {
                $issues['tips']++;
            }
        }

        // Punkty ataku i obrony zawodników: suma wyborów = dorobek klubu bez bonusu z pytań. Sparingi pomijamy, bo ich
        // dorobek celowo nie zapisuje się przy zawodniku (Squad::settle).
        $sums = [];
        foreach (DesignatedPlayer::where('matchday_id', $matchday->id)->where('counted', true)->where('matches', '>', 0)
            ->toBase()->get(['user_id', 'bot_id', 'score_set', 'attack', 'defense']) as $pick) {
            $key = Squad::clubKey($pick->user_id, $pick->bot_id).':'.$pick->score_set;
            $sums[$key]['attack'] = ($sums[$key]['attack'] ?? 0) + (int) $pick->attack;
            $sums[$key]['defense'] = ($sums[$key]['defense'] ?? 0) + (int) $pick->defense;
        }
        $friendlies = Friendlies::matchesOf($matchday);
        foreach ($scores as $score) {
            $club = Squad::clubKey($score->user_id, $score->bot_id);
            $set = $score->score_set->value;
            if (($score->user_id === null && $score->bot_id === null) || isset($friendlies[$club][$set])) {
                continue;
            }
            $sum = $sums[$club.':'.$set] ?? ['attack' => 0, 'defense' => 0];
            if ($sum['attack'] !== $score->offense_bonus - $score->question_offense || $sum['defense'] !== $score->defense_bonus - $score->question_defense) {
                $issues['players']++;
            }
        }

        return array_filter($issues);
    }

    /** Opis niezgodności dla admina. */
    public static function label(string $issue, int $count): string
    {
        return match ($issue) {
            'unsettled' => __('matches without a result: :count', ['count' => $count]),
            'score' => __('match results different from the points: :count', ['count' => $count]),
            'winner' => __('wrong winners: :count', ['count' => $count]),
            'advance' => __('cup promotions or eliminations: :count', ['count' => $count]),
            'tips' => __('points for tips: :count', ['count' => $count]),
            default => __('points of the fielded players: :count', ['count' => $count]),
        };
    }
}
