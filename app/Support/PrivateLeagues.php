<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Enums\RoleName;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\PrivateLeague;
use App\Models\Season;
use App\Models\TeamScore;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Prywatne ligi znajomych (25.12.2026, moduł Modules::PRIVATE_LEAGUES, na start wyłączony):
 *  - ligę zakłada gracz premium (Premium::isActive, do MAX_OWNED) i wysyła znajomym link z kodem; premium, które
 *    potem wygaśnie, nie zabiera ligi,
 *  - zaproszony dołącza jednym kliknięciem, także bez premium (do MAX_JOINED lig, liga do MAX_MEMBERS osób),
 *  - tabela ligi liczy się z tych samych punktów co gra: typ i bonusy kolejki (jak „Twój sezon”, PremiumStats::compare),
 *    za cały sezon, także kolejki sprzed dołączenia, więc nic nie trzeba osobno rozliczać,
 *  - założyciel zmienia nazwę, wymienia kod (stary link przestaje działać), usuwa członków i ligę; gdy sam wychodzi,
 *    liga przechodzi na najdłużej grającego członka.
 * Wyłączony moduł: strony zwracają 404 i znikają z menu, ligi i członkowie zostają.
 */
final class PrivateLeagues
{
    public const NAME_MAX = 40;

    /** Najwięcej członków jednej ligi (z założycielem). */
    public const MAX_MEMBERS = 50;

    /** Najwięcej lig założonych przez jednego gracza. */
    public const MAX_OWNED = 3;

    /** Najwięcej lig, do których gracz należy (z założonymi). */
    public const MAX_JOINED = 10;

    /** Kod zaproszenia: bez liter i cyfr do pomylenia (0/O, 1/I/L). */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const CODE_LENGTH = 8;

    public static function on(): bool
    {
        return Modules::enabled(Modules::PRIVATE_LEAGUES);
    }

    /** Czy gracz może zakładać ligi: premium (25.12.2026, decyzja admina), do tego warunki z canPlay. */
    public static function canFound(?User $user): bool
    {
        return self::canPlay($user) && Premium::isActive($user);
    }

    /** Czy gracz może dołączać do lig: potwierdzony mail, bez bana. */
    public static function canPlay(?User $user): bool
    {
        return $user !== null && $user->hasVerifiedEmail() && ! $user->hasRole(RoleName::Banned->value);
    }

    /** Nowa liga z założycielem jako pierwszym członkiem. Rzuca DomainException z komunikatem dla gracza. */
    public static function create(User $user, string $name): PrivateLeague
    {
        $name = self::cleanName($name);
        self::guard($user);
        if (! Premium::isActive($user)) {
            throw new DomainException(__('Only premium players can found private leagues. Anyone can join one.'));
        }

        if (PrivateLeague::where('owner_id', $user->id)->count() >= self::MAX_OWNED) {
            throw new DomainException(__('You can found at most :count private leagues.', ['count' => self::MAX_OWNED]));
        }
        if ($user->privateLeagues()->count() >= self::MAX_JOINED) {
            throw new DomainException(__('You can be in at most :count private leagues. Leave one first.', ['count' => self::MAX_JOINED]));
        }

        return DB::transaction(function () use ($user, $name): PrivateLeague {
            $league = PrivateLeague::create(['name' => $name, 'owner_id' => $user->id, 'code' => self::newCode()]);
            $league->members()->attach($user->id, ['joined_at' => now()]);

            return $league;
        });
    }

    /** Liga po kodzie z linku albo wpisanym ręcznie (wielkość liter, spacje i myślniki bez znaczenia). */
    public static function findByCode(string $code): ?PrivateLeague
    {
        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));

        return $code === '' ? null : PrivateLeague::where('code', $code)->first();
    }

    public static function join(User $user, PrivateLeague $league): void
    {
        self::guard($user);

        if ($league->hasMember($user->id)) {
            throw new DomainException(__('You are already in this league.'));
        }
        if ($league->members()->count() >= self::MAX_MEMBERS) {
            throw new DomainException(__('This league is full (:count players).', ['count' => self::MAX_MEMBERS]));
        }
        if ($user->privateLeagues()->count() >= self::MAX_JOINED) {
            throw new DomainException(__('You can be in at most :count private leagues. Leave one first.', ['count' => self::MAX_JOINED]));
        }

        $league->members()->attach($user->id, ['joined_at' => now()]);
    }

    /** Wyjście z ligi. Założyciel przekazuje ligę najdłużej grającemu członkowi, a gdy jest sam, liga znika. */
    public static function leave(User $user, PrivateLeague $league): void
    {
        DB::transaction(function () use ($user, $league): void {
            $league->members()->detach($user->id);

            if ($league->owner_id !== $user->id) {
                return;
            }

            $heir = $league->members()->orderBy('private_league_members.joined_at')->orderBy('private_league_members.id')->first();
            if ($heir) {
                $league->forceFill(['owner_id' => $heir->id])->save();
            } else {
                $league->delete();
            }
        });
    }

    /** Założyciel usuwa członka z ligi (siebie nie, do tego jest wyjście albo usunięcie ligi). */
    public static function remove(User $owner, PrivateLeague $league, int $userId): void
    {
        self::ownerOnly($owner, $league);
        if ($userId === $owner->id) {
            throw new DomainException(__('You cannot remove yourself. Leave or delete the league instead.'));
        }

        $league->members()->detach($userId);
    }

    public static function rename(User $owner, PrivateLeague $league, string $name): void
    {
        self::ownerOnly($owner, $league);
        $league->forceFill(['name' => self::cleanName($name)])->save();
    }

    /** Nowy kod zaproszenia: stary link przestaje działać, członkowie zostają. */
    public static function newInvite(User $owner, PrivateLeague $league): void
    {
        self::ownerOnly($owner, $league);
        $league->forceFill(['code' => self::newCode()])->save();
    }

    public static function delete(User $owner, PrivateLeague $league): void
    {
        self::ownerOnly($owner, $league);
        $league->delete();
    }

    /**
     * Sezony do tabeli ligi: aktywny i zakończone, od najnowszego.
     *
     * @return list<Season>
     */
    public static function seasons(): array
    {
        return array_values(Season::whereIn('status', [SeasonStatus::Active->value, SeasonStatus::Finished->value])
            ->orderByDesc('number')->get()->all());
    }

    /**
     * Tabela ligi w sezonie: punkty za typy i bonusy z rozegranych kolejek (jedna kolejka liczy się raz, pierwszy wiersz,
     * jak w PremiumStats::compare), dokładne wyniki, rozegrane kolejki i punkty w ostatniej kolejce. Kolejność: punkty,
     * dokładne wyniki, mniej rozegranych kolejek (lepsza średnia), nazwa. Członkowie bez punktów są na końcu z zerami.
     *
     * @return list<array{user: User, points: int, exact: int, played: int, last: int|null}>
     */
    public static function table(PrivateLeague $league, ?Season $season): array
    {
        $members = $league->members()->get()->keyBy('id');
        if ($members->isEmpty()) {
            return [];
        }

        $rows = [];
        foreach ($members as $id => $user) {
            $rows[(int) $id] = ['user' => $user, 'points' => 0, 'exact' => 0, 'played' => 0, 'last' => null];
        }

        if ($season) {
            $lastId = Matchday::where('season_id', $season->id)->where('status', MatchdayStatus::Played->value)
                ->orderByDesc('number')->value('id');
            $seen = [];

            TeamScore::query()
                ->join('matchdays', 'matchdays.id', '=', 'team_scores.matchday_id')
                ->where('matchdays.season_id', $season->id)
                ->where('matchdays.status', MatchdayStatus::Played->value)
                ->whereIn('team_scores.user_id', $members->keys()->all())
                ->orderBy('team_scores.id')
                ->toBase()
                ->select('team_scores.user_id', 'team_scores.matchday_id', 'team_scores.has_tip', 'team_scores.exact_hit',
                    'team_scores.tip_points', 'team_scores.offense_bonus', 'team_scores.defense_bonus')
                ->get()
                ->each(function (object $row) use (&$rows, &$seen, $lastId): void {
                    $userId = (int) $row->user_id;
                    $key = $userId.':'.$row->matchday_id;
                    if (isset($seen[$key]) || ! isset($rows[$userId])) {
                        return;
                    }
                    $seen[$key] = true;

                    $points = (int) $row->tip_points + (int) $row->offense_bonus + (int) $row->defense_bonus;
                    $rows[$userId]['points'] += $points;
                    $rows[$userId]['exact'] += (int) (bool) $row->exact_hit;
                    $rows[$userId]['played'] += (int) (bool) $row->has_tip;
                    if ($lastId !== null && (int) $row->matchday_id === (int) $lastId) {
                        $rows[$userId]['last'] = $points;
                    }
                });
        }

        $rows = array_values($rows);
        usort($rows, fn (array $a, array $b) => [$b['points'], $b['exact'], $a['played'], self::teamName($a['user'])]
            <=> [$a['points'], $a['exact'], $b['played'], self::teamName($b['user'])]);

        return $rows;
    }

    /**
     * Miejsce gracza i liczba członków w tabeli ligi (lista „Moje ligi”).
     *
     * @return array{place: int, of: int, points: int}|null
     */
    public static function placeOf(PrivateLeague $league, ?Season $season, int $userId): ?array
    {
        $table = self::table($league, $season);
        foreach ($table as $i => $row) {
            if ($row['user']->id === $userId) {
                return ['place' => $i + 1, 'of' => count($table), 'points' => $row['points']];
            }
        }

        return null;
    }

    /** Sezon tabeli domyślnie: aktywny, a bez niego ostatni zakończony. */
    public static function defaultSeason(): ?Season
    {
        return Season::current() ?? Season::where('status', SeasonStatus::Finished->value)->orderByDesc('number')->first();
    }

    public static function teamName(User $user): string
    {
        return $user->team_name ?: $user->name;
    }

    private static function guard(User $user): void
    {
        if (! self::on()) {
            throw new DomainException(__('Private leagues are turned off.'));
        }
        if (! self::canPlay($user)) {
            throw new DomainException(__('Confirm your email to play in private leagues.'));
        }
    }

    private static function ownerOnly(User $user, PrivateLeague $league): void
    {
        if ($league->owner_id !== $user->id) {
            throw new DomainException(__('Only the founder can do this.'));
        }
    }

    private static function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', strip_tags($name)));
        if (mb_strlen($name) < 3) {
            throw new DomainException(__('The league name needs at least 3 characters.'));
        }

        return mb_substr($name, 0, self::NAME_MAX);
    }

    private static function newCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (PrivateLeague::where('code', $code)->exists());

        return $code;
    }
}
