<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\Friendly;
use App\Models\Matchday;
use App\Models\SeasonTeam;

/**
 * Rywale w tle kart składów (MolaQ, 28.12.2026, partials/my-squads): dla każdego typu rozgrywek gracza w kolejce strefy
 * kart z herbem i nazwą rywala. Liga Legend: dwie strefy po trzy pola (dwa pojedynki), jedna, gdy zostały dwie drużyny.
 * Puchar Polski i fazy pucharowe pucharów europejskich mają stałą drabinkę (CupBracket): gdy rywal nie jest jeszcze
 * znany, strefa pokazuje parę, z której przyjdzie („lub”), albo czterech możliwych rywali; dalej już tylko etykietę.
 * Sparing: rywal ze sparingu, a miejsce z puli bez rywala: „Rywal wkrótce”.
 *
 * Strefa: teams (0-4 drużyny: name, team, user_id, bot) i label (gdy rywal nieznany albo zamiast nazwy).
 */
final class SquadRivals
{
    /** Najwięcej możliwych rywali w strefie (dalej sama etykieta). */
    public const MAX_CANDIDATES = 4;

    /**
     * @return array<string, list<array{teams: list<array{name: string, team: ?SeasonTeam, user_id: ?int, bot: bool}>, label: ?string}>>
     */
    public static function for(int $userId, Matchday $matchday): array
    {
        $out = [];
        $round = (int) $matchday->number;
        $team = SeasonTeam::where('season_id', $matchday->season_id)->where('user_id', $userId)->first();

        if ($team) {
            $entries = CompetitionEntry::with('competition')->where('season_team_id', $team->id)
                ->where(fn ($q) => $q->whereNull('eliminated_round')->orWhere('eliminated_round', '>=', $round))
                ->get();

            foreach ($entries as $entry) {
                /** @var Competition $competition */
                $competition = $entry->competition;
                $type = $competition->type;
                $set = $type->scoreSet()->value;
                $fixtures = Fixture::with(['home.seasonTeam', 'away.seasonTeam'])->where('competition_id', $entry->competition_id)->where('round', $round)
                    ->where(fn ($q) => $q->where('home_entry_id', $entry->id)->orWhere('away_entry_id', $entry->id))
                    ->orderBy('id')->get();

                $zones = [];
                foreach ($fixtures as $fixture) {
                    if ($fixture->isBye()) {
                        $zones[] = ['teams' => [['name' => Fixture::virtualOpponent(), 'team' => null, 'user_id' => null, 'bot' => false]], 'label' => null];

                        continue;
                    }
                    $rival = self::seasonTeam((int) $fixture->home_entry_id === (int) $entry->id ? $fixture->away : $fixture->home);
                    $zones[] = $rival
                        ? ['teams' => [self::team($rival)], 'label' => null]
                        : self::bracketZone($entry, $round);
                }

                if ($zones === []) {
                    $zones = $type === CompetitionType::Legends
                        ? array_fill(0, 2, ['teams' => [], 'label' => (string) __('Rival after matchday :number', ['number' => $round - 1])])
                        : [self::bracketZone($entry, $round)];
                }

                $out[$set] = $zones;
            }
        }

        if (Friendlies::on()) {
            foreach (Friendlies::acceptedIn($userId, $matchday) as $set => $friendly) {
                $out[$set] = [self::friendlyZone($friendly, $userId)];
            }
            foreach (Friendlies::reservedInRound($userId, (int) $matchday->season_id, $round) as $set) {
                $out[$set] ??= [['teams' => [], 'label' => (string) __('Rival soon')]];
            }
        }

        return $out;
    }

    /**
     * Rywal ze sparingu: drużyna gracza albo bot.
     *
     * @return array{teams: list<array{name: string, team: ?SeasonTeam, user_id: ?int, bot: bool}>, label: ?string}
     */
    private static function friendlyZone(Friendly $friendly, int $userId): array
    {
        if ($friendly->challenger_id === $userId && $friendly->opponent_bot_id !== null) {
            return ['teams' => [['name' => $friendly->rivalName($userId), 'team' => null, 'user_id' => (int) $friendly->opponent_bot_id, 'bot' => true]], 'label' => null];
        }
        $rival = $friendly->rivalOf($userId);

        return $rival
            ? ['teams' => [['name' => Friendlies::teamName($rival), 'team' => null, 'user_id' => $rival->id, 'bot' => false]], 'label' => null]
            : ['teams' => [], 'label' => (string) __('Rival soon')];
    }

    /**
     * Rywal z drabinki, gdy jeszcze go nie ma w meczu rundy: miejsce gracza z jego ostatniego znanego meczu (zwycięzca
     * zajmuje lepsze, czyli niższe miejsce pary), mecz rundy z tym miejscem i możliwi rywale z miejsca naprzeciwko.
     *
     * @return array{teams: list<array{name: string, team: ?SeasonTeam, user_id: ?int, bot: bool}>, label: ?string}
     */
    private static function bracketZone(CompetitionEntry $entry, int $round): array
    {
        $unknown = ['teams' => [], 'label' => (string) __('Rival not known yet')];
        $last = Fixture::where('competition_id', $entry->competition_id)->where('round', '<', $round)
            ->where(fn ($q) => $q->where('home_entry_id', $entry->id)->orWhere('away_entry_id', $entry->id))
            ->whereNotNull('home_seat')->whereNotNull('away_seat')
            ->orderByDesc('round')->first();
        if (! $last) {
            return $unknown;
        }

        $seat = min((int) $last->home_seat, (int) $last->away_seat);
        $opponentSeat = null;
        for ($r = (int) $last->round + 1; $r <= $round; $r++) {
            $fixture = self::bySeat($entry->competition_id, $r, $seat);
            if (! $fixture) {
                return $unknown;
            }
            $other = (int) $fixture->home_seat === $seat ? (int) $fixture->away_seat : (int) $fixture->home_seat;
            if ($r === $round) {
                $opponentSeat = $other;
            } else {
                $seat = min($seat, $other);
            }
        }

        $teams = $opponentSeat ? self::candidates($entry->competition_id, $round, $opponentSeat) : null;
        if ($teams === null || $teams === []) {
            return $unknown;
        }

        return ['teams' => $teams, 'label' => count($teams) > 2 ? (string) __('One of :n', ['n' => count($teams)]) : null];
    }

    private static function bySeat(int $competitionId, int $round, int $seat): ?Fixture
    {
        return Fixture::with(['home.seasonTeam', 'away.seasonTeam'])->where('competition_id', $competitionId)->where('round', $round)
            ->where(fn ($q) => $q->where('home_seat', $seat)->orWhere('away_seat', $seat))->first();
    }

    /**
     * Kto może zająć miejsce w rundzie: drużyna już wpisana albo zwycięzca pary z poprzedniej rundy, której lepsze
     * miejsce to $seat (rekurencyjnie, do MAX_CANDIDATES). Null: więcej możliwych rywali albo brak danych.
     *
     * @return list<array{name: string, team: ?SeasonTeam, user_id: ?int, bot: bool}>|null
     */
    private static function candidates(int $competitionId, int $round, int $seat): ?array
    {
        $fixture = self::bySeat($competitionId, $round, $seat);
        $holder = $fixture ? self::seasonTeam((int) $fixture->home_seat === $seat ? $fixture->home : $fixture->away) : null;
        if ($holder) {
            return [self::team($holder)];
        }
        if ($round <= 1) {
            return null;
        }

        $previous = Fixture::with(['home.seasonTeam', 'away.seasonTeam'])->where('competition_id', $competitionId)->where('round', $round - 1)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('home_seat', $seat)->where('away_seat', '>', $seat))
                ->orWhere(fn ($w) => $w->where('away_seat', $seat)->where('home_seat', '>', $seat)))
            ->first();
        if (! $previous) {
            return null;
        }
        if ($previous->winner_entry_id !== null) {
            $winner = self::seasonTeam((int) $previous->winner_entry_id === (int) $previous->home_entry_id ? $previous->home : $previous->away);

            return $winner ? [self::team($winner)] : null;
        }

        $out = [];
        foreach ([(int) $previous->home_seat, (int) $previous->away_seat] as $s) {
            $more = self::candidates($competitionId, $round - 1, $s);
            if ($more === null) {
                return null;
            }
            $out = [...$out, ...$more];
            if (count($out) > self::MAX_CANDIDATES) {
                return null;
            }
        }

        return $out;
    }

    /** Zespół wpisu w rozgrywkach (null: miejsce jeszcze puste). */
    private static function seasonTeam(mixed $entry): ?SeasonTeam
    {
        $team = $entry instanceof CompetitionEntry ? $entry->seasonTeam : null;

        return $team instanceof SeasonTeam ? $team : null;
    }

    /** @return array{name: string, team: SeasonTeam, user_id: ?int, bot: bool} */
    private static function team(SeasonTeam $team): array
    {
        return ['name' => (string) $team->name, 'team' => $team, 'user_id' => null, 'bot' => false];
    }
}
