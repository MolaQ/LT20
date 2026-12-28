<?php

namespace App\Support;

use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\LechPlayer;
use App\Models\Matchday;
use App\Models\SeasonTeam;
use App\Models\User;

/**
 * „Twoje składy w tej kolejce” na stronie głównej (18.11.2026): rozgrywki gracza w kolejce (nazwa i barwy jak w systemie),
 * limit zawodników i wystawieni z numerem, wychowankiem, formą (MatchReport) i doświadczeniem w klubie gracza.
 * Od 28.12.2026 (MolaQ): rywale w tle kart (SquadRivals), sparing w nagłówku jako „Sparing”, miejsce z puli bez rywala
 * (kind soon) z losowaniem i wyborem rywala; wolne miejsca na sparing osobno (freeSlots).
 */
final class MySquads
{
    /**
     * @return list<array{set: string, name: string, key: string, max: int, kind: string, rivals: list<array<string, mixed>>, players: list<array{number: int|null, name: string, academy: bool, form: float, experience: float}>}>
     */
    public static function for(int $userId, Matchday $matchday): array
    {
        $sets = PlayerCompetitions::types($userId, $matchday->season_id, $matchday->number);
        if ($sets === []) {
            return [];
        }

        $colors = PlayerCompetitions::colors($userId, $matchday->season_id);
        $names = [];
        $teamId = SeasonTeam::where('season_id', $matchday->season_id)->where('user_id', $userId)->value('id');
        if ($teamId) {
            foreach (Competition::whereIn('id', CompetitionEntry::where('season_team_id', $teamId)->select('competition_id'))->get() as $competition) {
                $names[$competition->type->scoreSet()->value] = (string) ($competition->name ?: $competition->type->label());
            }
        }

        // Sparingi: karta nazywa się od rywala, a miejsce w puli bez rywala „Sparing · rywal wkrótce” (barwy sparingów).
        // Rywal stoi w tle karty, więc nagłówek sparingu to samo „Sparing” (28.12.2026).
        $kinds = [];
        foreach (Friendlies::acceptedIn($userId, $matchday) as $set => $friendly) {
            $names[$set] = __('Friendly');
            $colors[$set] = Friendlies::COLORS;
            $kinds[$set] = 'friendly';
        }
        foreach (Friendlies::reservedInRound($userId, $matchday->season_id, $matchday->number) as $set) {
            if (! isset($kinds[$set])) {
                $names[$set] = __('Friendly');
                $kinds[$set] = 'soon';
            }
            $colors[$set] = Friendlies::COLORS;
        }
        $rivals = SquadRivals::for($userId, $matchday);

        $picks = Squad::picks($userId, null, $matchday);
        $players = LechPlayer::whereIn('id', collect($picks)->flatten()->all())->get()->keyBy('id');
        $experience = Squad::clubExperience($userId, null);
        $form = MatchReport::formTotals();
        $max = Designation::value('max_players');

        $out = [];
        foreach ($sets as $set) {
            $list = [];
            foreach ($picks[$set->value] ?? [] as $id) {
                $player = $players->get($id);
                if ($player) {
                    $list[] = [
                        'number' => $player->number,
                        'name' => self::short($player->name),
                        'academy' => $player->is_academy,
                        'form' => (float) ($form[$id] ?? 0.0),
                        'experience' => (float) ($experience[$id] ?? 0.0),
                    ];
                }
            }
            $out[] = [
                'set' => $set->value,
                'name' => $names[$set->value] ?? (string) $set->scoreSetLabel(),
                'key' => $colors[$set->value] ?? 'league_1',
                'max' => $max,
                'kind' => $kinds[$set->value] ?? 'competition',
                'rivals' => $rivals[$set->value] ?? [],
                'players' => $list,
            ];
        }

        return $out;
    }

    /**
     * Wolne miejsca na sparing w kolejce (28.12.2026): typy rozgrywek bez rozgrywek, sparingu i miejsca z puli, tylko
     * w kolejce, na którą można umawiać sparingi (Friendlies::arrangeable). Kafelek z dopisaniem do puli, losowaniem i listą.
     *
     * @return list<string>
     */
    public static function freeSlots(int $userId, Matchday $matchday): array
    {
        $user = User::with('roles')->find($userId);
        if (! $user || ! Friendlies::arrangeable($matchday) || Friendlies::blocker($user, $matchday) !== null) {
            return [];
        }
        $taken = array_map(fn ($t) => $t->value, PlayerCompetitions::types($userId, $matchday->season_id, $matchday->number));

        return array_values(array_diff(Friendlies::openSets($userId, $matchday), $taken));
    }

    /** „Bartosz Mrozek” => „B. Mrozek”, żeby nazwisko mieściło się w wąskiej kolumnie. */
    public static function short(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];

        return count($parts) > 1 ? mb_substr($parts[0], 0, 1).'. '.implode(' ', array_slice($parts, 1)) : trim($name);
    }
}
