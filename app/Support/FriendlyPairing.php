<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Models\Automat;
use App\Models\Competition;
use App\Models\Friendly;
use App\Models\Matchday;
use App\Models\SeasonTeam;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Automatyczne sparingi (decyzje MolaQ z 11.12.2026):
 *  - automaty same akceptują każde wyzwanie, a godzinę przed meczem łączą się w pary między sobą: najpierw każdy
 *    po jednym sparingu, potem po dwa itd., aż do wolnych typów rozgrywek (Friendlies::MAX_FRIENDLIES); para gra
 *    w kolejce najwyżej raz, a przy nieparzystej liczbie najsłabszy automat zostaje bez sparingu (bez botów),
 *  - pula sparingów: gracz, który się do niej dopisze, sam akceptuje wyzwania i od razu dostaje sparing z najlepszym
 *    automatem, który ma wolne miejsce (najpierw automaty z najmniejszą liczbą sparingów w kolejce); w kolejnych
 *    kolejkach tak samo, dopóki nie ma w nich żadnego sparingu,
 *  - na 3 godziny przed meczem gracz z puli, który nie ma sparingu, gra z najlepszym botem z wolnym miejscem
 *    (bot typuje i wystawia skład jak w każdych rozgrywkach),
 *  - „najlepszy” i „najsłabszy” według listy sezonu z bieżących wyników: wyższa liga przed niższą, w lidze miejsce
 *    w tabeli; bez ligi na końcu.
 */
final class FriendlyPairing
{
    /** Ile minut przed pierwszym gwizdkiem automaty łączą się w pary. */
    public const MINUTES_BEFORE = 60;

    /** Ile minut przed pierwszym gwizdkiem gracz z puli bez rywala dostaje bota. */
    public const BOT_MINUTES_BEFORE = 180;

    /** Z harmonogramu (automats:run, co minutę): sparingi graczy z puli, a godzinę przed meczem pary automatów. */
    public static function run(): int
    {
        if (! Friendlies::on()) {
            return 0;
        }

        try {
            $matchday = Friendlies::nextMatchday();
            if ($matchday === null) {
                return 0;
            }

            $created = 0;
            $rank = null;
            // Na 3 godziny przed meczem gracz z puli, który nie znalazł rywala, gra z najlepszym wolnym botem.
            $withBots = $matchday->kickoff_at !== null && now()->gte($matchday->kickoff_at->copy()->subMinutes(self::BOT_MINUTES_BEFORE));
            foreach (User::with('roles')->where('friendly_pool', true)->whereNotIn('id', Automat::select('user_id'))->get() as $user) {
                if (Friendlies::activeFor($user->id, $matchday)->isNotEmpty()) {
                    continue;
                }
                if (self::withAutomat($user, $matchday, $rank ??= self::rank($matchday->season_id)) || ($withBots && self::withBot($user, $matchday))) {
                    $created++;
                }
            }

            $key = 'friendlies.automats-paired.'.$matchday->id;
            if ($matchday->kickoff_at && now()->gte($matchday->kickoff_at->copy()->subMinutes(self::MINUTES_BEFORE)) && ! Cache::has($key)) {
                $created += self::automats($matchday);
                Cache::put($key, true, now()->addDays(2));
            }

            return $created;
        } catch (Throwable $e) {
            Log::error('Friendly pairing: '.$e->getMessage());

            return 0;
        }
    }

    /** Gracz dopisuje się do puli: przyjmuje czekające wyzwania i dostaje sparing z automatem w najbliższej kolejce. */
    public static function join(User $user): ?Friendly
    {
        $user->forceFill(['friendly_pool' => true])->save();
        $matchday = Friendlies::nextMatchday();

        if ($matchday === null) {
            return null;
        }

        foreach (Friendly::with('challenger')->where('matchday_id', $matchday->id)->where('opponent_id', $user->id)->where('status', Friendly::PENDING)->get() as $pending) {
            try {
                Friendlies::accept($pending, $user);
            } catch (\DomainException) {
                // Brak miejsca albo ta para już gra: wyzwanie czeka dalej.
            }
        }

        // Gracz jest na stronie i widzi rywala od razu: bez pusha i maila.
        return Friendlies::activeFor($user->id, $matchday)->isEmpty() ? self::withAutomat($user, $matchday, null, false) : null;
    }

    /** Gracz wypisuje się z puli (umówione sparingi zostają). */
    public static function leave(User $user): void
    {
        $user->forceFill(['friendly_pool' => false])->save();
    }

    /**
     * Sparing gracza z najlepszym automatem, który ma wolne miejsce (najpierw automaty z najmniejszą liczbą sparingów).
     *
     * @param  array<int, int>|null  $rank  lista sezonu (rank()), gdy już policzona
     */
    public static function withAutomat(User $user, Matchday $matchday, ?array $rank = null, bool $notify = true): ?Friendly
    {
        if (Friendlies::blocker($user, $matchday) !== null) {
            return null;
        }

        $candidates = [];
        foreach (self::automatUsers() as $automat) {
            if ($automat->id === $user->id || Friendlies::paired($user->id, $automat->id, $matchday)
                || Friendlies::blocker($automat, $matchday) !== null) {
                continue;
            }
            $candidates[] = $automat;
        }

        if ($candidates === []) {
            return null;
        }

        $rank ??= self::rank($matchday->season_id);
        // Najpierw rywale, z którymi gracz jeszcze nie grał w sezonie (13.12.2026), potem najmniej zajęci i najlepsi.
        $met = Friendlies::meetings($user->id, $matchday->season_id);
        usort($candidates, fn (User $a, User $b) => [$met[$a->id] ?? 0, Friendlies::activeFor($a->id, $matchday)->count(), $rank[$a->id] ?? PHP_INT_MAX, $a->id]
            <=> [$met[$b->id] ?? 0, Friendlies::activeFor($b->id, $matchday)->count(), $rank[$b->id] ?? PHP_INT_MAX, $b->id]);

        $friendly = self::create($user, $candidates[0], $matchday);
        if ($friendly && $notify) {
            Friendlies::notifyAssigned($user, $friendly);
        }

        return $friendly;
    }

    /**
     * Pary automatów w kolejce: w każdej rundzie automaty z wolnym miejscem i najmniejszą liczbą sparingów, od najlepszego,
     * każdy z najbliższym na liście, z którym jeszcze w tej kolejce nie gra; ostatni bez pary zostaje bez sparingu.
     */
    public static function automats(Matchday $matchday): int
    {
        $rank = self::rank($matchday->season_id);
        $automats = self::automatUsers();
        usort($automats, fn (User $a, User $b) => [$rank[$a->id] ?? PHP_INT_MAX, $a->id] <=> [$rank[$b->id] ?? PHP_INT_MAX, $b->id]);

        $created = 0;
        for ($level = 1; $level <= Friendlies::MAX_FRIENDLIES; $level++) {
            $queue = array_values(array_filter($automats, fn (User $automat) => Friendlies::activeFor($automat->id, $matchday)->count() < $level
                && Friendlies::blocker($automat, $matchday) === null));

            while (count($queue) > 1) {
                $first = array_shift($queue);
                // Rywal: najbliższy na liście spośród tych, z którymi w sezonie grał najmniej razy (13.12.2026).
                $met = Friendlies::meetings($first->id, $matchday->season_id);
                $best = null;
                foreach ($queue as $index => $rival) {
                    if (! Friendlies::paired($first->id, $rival->id, $matchday)
                        && ($best === null || ($met[$rival->id] ?? 0) < ($met[$queue[$best]->id] ?? 0))) {
                        $best = $index;
                    }
                }
                if ($best !== null) {
                    if (self::create($first, $queue[$best], $matchday)) {
                        $created++;
                    }
                    unset($queue[$best]);
                    $queue = array_values($queue);
                }
            }
        }

        return $created;
    }

    /**
     * Lista sezonu z bieżących wyników: user_id => miejsce (1 = najlepszy). Wyższa liga przed niższą, w lidze miejsce
     * w tabeli, potem gracze bez ligi według listy sezonu.
     *
     * @return array<int, int>
     */
    public static function rank(int $seasonId): array
    {
        $order = [];
        foreach (self::teams($seasonId) as $team) {
            if ($team->user_id !== null && ! isset($order[$team->user_id])) {
                $order[$team->user_id] = count($order) + 1;
            }
        }

        return $order;
    }

    /**
     * Zespoły sezonu (ludzie i boty) w kolejności listy sezonu z bieżących wyników: wyższa liga przed niższą, w lidze
     * miejsce w tabeli, potem zespoły bez ligi według listy sezonu.
     *
     * @return list<SeasonTeam>
     */
    public static function teams(int $seasonId): array
    {
        $order = [];
        $leagues = Competition::where('season_id', $seasonId)->where('type', CompetitionType::League->value)->orderBy('tier')->orderBy('division')->orderBy('id')->get();

        foreach ($leagues as $league) {
            foreach (Standings::for($league)->values() as $row) {
                $order[$row['team']->id] ??= $row['team'];
            }
        }

        foreach (SeasonTeam::where('season_id', $seasonId)->orderBy('position')->get() as $team) {
            $order[$team->id] ??= $team;
        }

        return array_values($order);
    }

    /**
     * Sparing gracza z najlepszym botem sezonu (lista sezonu), który ma wolne miejsce. Bot typuje i wystawia skład
     * jak w każdych rozgrywkach (ScoreMatchday).
     */
    public static function withBot(User $user, Matchday $matchday): ?Friendly
    {
        $mine = Friendlies::blocker($user, $matchday) === null ? (Friendlies::openSets($user->id, $matchday)[0] ?? null) : null;
        if ($mine === null) {
            return null;
        }

        foreach (self::teams($matchday->season_id) as $team) {
            if ($team->bot_id === null || $team->user_id !== null
                || Friendly::where('matchday_id', $matchday->id)->where('challenger_id', $user->id)->where('opponent_bot_id', $team->bot_id)->whereIn('status', [Friendly::PENDING, Friendly::ACCEPTED])->exists()) {
                continue;
            }
            $theirs = Friendlies::botOpenSets($team, $matchday)[0] ?? null;
            if ($theirs === null) {
                continue;
            }

            $friendly = Friendly::create([
                'matchday_id' => $matchday->id,
                'challenger_id' => $user->id,
                'opponent_bot_id' => $team->bot_id,
                'token' => Str::random(32),
                'challenger_set' => $mine,
                'opponent_set' => $theirs,
                'status' => Friendly::ACCEPTED,
            ]);
            Friendlies::notifyAssigned($user, $friendly);

            return $friendly;
        }

        return null;
    }

    /**
     * Konta aktywnych automatów, które mogą grać.
     *
     * @return array<int, User>
     */
    private static function automatUsers(): array
    {
        return Automat::with('user.roles')->where('active', true)->get()
            ->map(fn (Automat $automat) => $automat->user)
            ->filter(fn (?User $user) => $user !== null && Players::canPlay($user))
            ->values()->all();
    }

    /** Przyjęty od razu sparing dwóch graczy, każdy w swoim pierwszym wolnym typie rozgrywek. */
    private static function create(User $challenger, User $opponent, Matchday $matchday): ?Friendly
    {
        $mine = Friendlies::openSets($challenger->id, $matchday)[0] ?? null;
        $theirs = Friendlies::openSets($opponent->id, $matchday)[0] ?? null;

        if ($mine === null || $theirs === null || Friendlies::paired($challenger->id, $opponent->id, $matchday)) {
            return null;
        }

        $friendly = Friendly::create([
            'matchday_id' => $matchday->id,
            'challenger_id' => $challenger->id,
            'opponent_id' => $opponent->id,
            'token' => Str::random(32),
            'challenger_set' => $mine,
            'opponent_set' => $theirs,
            'status' => Friendly::ACCEPTED,
        ]);

        Automats::refresh($challenger->id, $matchday);
        Automats::refresh($opponent->id, $matchday);

        return $friendly;
    }
}
