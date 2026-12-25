<?php

namespace App\Support;

use App\Enums\CompetitionType;
use App\Enums\MatchdayStatus;
use App\Models\Automat;
use App\Models\Bot;
use App\Models\Competition;
use App\Models\DesignatedPlayer;
use App\Models\Friendly;
use App\Models\Matchday;
use App\Models\SeasonTeam;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Automatyczne sparingi (decyzje MolaQ z 11.12.2026, zmienione 13.12.2026):
 *  - wyzwanie do drużyny od razu jest sparingiem (bez akceptacji), także losowanie na stronie sparingów,
 *  - pula sparingów: gracz w puli ma pewne miejsca w każdym wolnym typie rozgrywek (Friendlies::reservedInRound)
 *    i od razu ustawia na nie skład; od rozliczenia poprzedniej kolejki (readyToPair) gracze z puli od razu łączą się
 *    w pary między sobą (najpierw pary, które jeszcze ze sobą nie grały),
 *  - od 17.12.2026 (MolaQ) obowiązuje fill(): jeden dobór puli 3 godziny przed meczem według tabeli sparingów, bez botów;
 *    poniższe punkty opisują wcześniejsze zasady,
 *  - ludzie przed maszynami (MolaQ, 16.12.2026): miejsce bez ludzkiego rywala czeka na kolejnych graczy z puli
 *    i na losowanie. Dopiero 3 godziny przed meczem (fallback) dostaje automat, a na samym końcu bota (z listy sezonu,
 *    a gdy zabraknie, także pauzującego), więc żadne miejsce nie zostaje puste. Sparingi z botami przydzielone
 *    wcześniej są wtedy odwoływane (cancelEarlyBots), żeby ich miejsca dostały ludzi,
 *  - automaty są zawsze w puli (jak gracz po kliknięciu „Dołącz do puli”), ale w pary z ludźmi i między sobą łączą się
 *    dopiero 3 godziny przed meczem: najpierw każdy po jednym sparingu, potem po dwa itd., aż do wolnych typów
 *    rozgrywek; para gra w kolejce najwyżej raz,
 *  - „najlepszy” i „najsłabszy” według listy sezonu z bieżących wyników: wyższa liga przed niższą, w lidze miejsce
 *    w tabeli; bez ligi na końcu.
 */
final class FriendlyPairing
{
    /** Najpóźniej tyle minut przed pierwszym gwizdkiem pula dostaje rywali, nawet gdy poprzednia kolejka czeka na rozliczenie. */
    public const BOT_MINUTES_BEFORE = 180;

    /** Z harmonogramu (automats:run, co minutę): po rozliczeniu poprzedniej kolejki sparingi graczy z puli i pary automatów. */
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

            // Wyzwania sprzed zmiany zasad (13.12.2026) czekające na odpowiedź: przyjęte, a gdy się nie da, odwołane.
            $created = self::acceptWaiting($matchday);
            // Od rozliczenia poprzedniej kolejki gracze z puli łączą się w pary między sobą; automaty i boty dopiero
            // 3 godziny przed meczem (16.12.2026), a wcześniejsze sparingi z botami są odwoływane.
            if (! self::readyToPair($matchday)) {
                return $created;
            }
            if (! self::fallback($matchday)) {
                self::cancelEarlyBots($matchday);
            }

            return $created + self::fill($matchday);
        } catch (Throwable $e) {
            Log::error('Friendly pairing: '.$e->getMessage());

            return 0;
        }
    }

    /**
     * Czy wolne miejsca puli dostają już rywali (16.12.2026): gdy wszystkie wcześniejsze kolejki sezonu są rozliczone
     * (wtedy znane są już pary pucharów, więc i wolne typy rozgrywek), a najpóźniej 3 godziny przed meczem.
     */
    public static function readyToPair(Matchday $matchday): bool
    {
        if (self::fallback($matchday)) {
            return true;
        }

        return ! Matchday::where('season_id', $matchday->season_id)
            ->where('id', '!=', $matchday->id)
            ->where('is_draft', false)
            ->where('status', MatchdayStatus::Planned->value)
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '<', $matchday->kickoff_at ?? now())
            ->exists();
    }

    /** Czy wolne miejsca dostają już automaty i boty (16.12.2026): dopiero 3 godziny przed pierwszym gwizdkiem. */
    public static function fallback(Matchday $matchday): bool
    {
        return $matchday->kickoff_at !== null && now()->gte($matchday->kickoff_at->copy()->subMinutes(self::BOT_MINUTES_BEFORE));
    }

    /**
     * Sparingi z puli z botem, przydzielone przed czasem (16.12.2026): odwołane, żeby ich miejsca dostali ludzie
     * (gracze z puli i losowanie). Zwraca liczbę odwołanych.
     */
    public static function cancelEarlyBots(Matchday $matchday): int
    {
        return Friendly::where('matchday_id', $matchday->id)->where('origin', Friendly::ORIGIN_POOL)->whereNotNull('opponent_bot_id')
            ->whereIn('status', [Friendly::PENDING, Friendly::ACCEPTED])->whereNull('settled_at')
            ->update(['status' => Friendly::CANCELLED]);
    }

    /** Gracz dopisuje się do puli: przyjmuje czekające wyzwania i ma pewne miejsca w najbliższej kolejce. */
    public static function join(User $user): ?Friendly
    {
        $user->forceFill(['friendly_pool' => true, 'friendly_pool_opt_out' => false])->save();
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

        // Pewne miejsca (Friendlies::reservedInRound): po rozliczeniu poprzedniej kolejki rywale od razu (16.12.2026).
        if (self::readyToPair($matchday)) {
            self::fill($matchday);
        }

        return Friendlies::activeFor($user->id, $matchday)->first();
    }

    /**
     * Gracz wypisuje się z puli (umówione sparingi zostają). Pewne miejsca bez rywala w najbliższej kolejce znikają,
     * a z nimi zawodnicy wybrani na te miejsca (gracz sam rezygnuje, więc nie zostają w składzie bez meczu).
     */
    public static function leave(User $user): void
    {
        $matchday = Friendlies::nextMatchday();
        $reserved = $matchday ? Friendlies::reservedInRound($user->id, $matchday->season_id, $matchday->number) : [];
        // Sam się wypisał: nie wraca do puli na nowy sezon (17.12.2026).
        $user->forceFill(['friendly_pool' => false, 'friendly_pool_opt_out' => true])->save();

        if ($matchday && $reserved !== []) {
            DesignatedPlayer::where('matchday_id', $matchday->id)->where('user_id', $user->id)->whereIn('score_set', $reserved)->delete();
        }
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

    /** Pary automatów w kolejce (pairUp): ostatni bez pary zostaje bez sparingu. */
    public static function automats(Matchday $matchday): int
    {
        return self::pairUp(self::automatUsers(), $matchday);
    }

    /**
     * Dobór puli (MolaQ, 17.12.2026): do 3 godzin przed meczem pula sama nikogo nie łączy (gracze losują, wskazują
     * i wysyłają linki). 3 godziny przed gwizdkiem (fallback) wszystkie wolne miejsca drużyn z puli łączą się w pary
     * rundami (najpierw po jednym sparingu, potem po dwa itd.) w kolejności tabeli sparingów (automaty na końcu):
     * najpierw rywal, z którym drużyna jeszcze nie grała, a gdy zostają tylko znajomi, najwyżej w tabeli. Para gra
     * w kolejce najwyżej raz. Bez botów: kto zostanie bez pary, ma pusty slot i może sam znaleźć rywala.
     * Zwraca liczbę nowych sparingów.
     */
    public static function fill(Matchday $matchday, ?bool $fallback = null): int
    {
        $fallback ??= self::fallback($matchday);
        // Automaty też są w puli (13.12.2026) i mają pewne miejsca jak gracze.
        $users = User::with('roles')->where('friendly_pool', true)->get()
            ->filter(fn (User $user) => Players::canPlay($user))->values();
        if ($users->isEmpty() || ! $fallback) {
            return 0;
        }

        // Otwarte linki graczy z puli, których nikt nie otworzył, ustępują miejsca pewnemu rywalowi.
        Friendly::where('matchday_id', $matchday->id)->where('status', Friendly::PENDING)->whereNull('opponent_id')
            ->whereIn('challenger_id', $users->pluck('id'))->update(['status' => Friendly::CANCELLED]);

        $open = $users->filter(fn (User $user) => Friendlies::blocker($user, $matchday) === null)->values()->all();

        return self::pairUp($open, $matchday, self::poolOrder($matchday->season_id));
    }

    /**
     * Kolejność doboru puli: user_id => miejsce. Najpierw ludzie według tabeli sparingów (Friendlies::ranking), potem
     * według listy sezonu, a automaty na końcu (uzupełniają braki po ludziach).
     *
     * @return array<int, int>
     */
    public static function poolOrder(int $seasonId): array
    {
        $automats = array_map(fn (User $user) => $user->id, self::automatUsers());
        $ids = [];
        foreach (Friendlies::ranking($seasonId, null) as $row) {
            $ids[] = $row['user']->id;
        }
        $ids = [...$ids, ...array_keys(self::rank($seasonId))];
        $humans = array_values(array_unique(array_filter($ids, fn (int $id) => ! in_array($id, $automats, true))));
        $order = [];
        foreach ([...$humans, ...$automats] as $id) {
            $order[$id] ??= count($order) + 1;
        }

        return $order;
    }

    /** Wyzwania do drużyny czekające na odpowiedź (sprzed 13.12.2026): przyjęte od razu, a gdy się nie da, odwołane. */
    private static function acceptWaiting(Matchday $matchday): int
    {
        $accepted = 0;
        foreach (Friendly::with(['challenger', 'opponent'])->where('matchday_id', $matchday->id)->where('status', Friendly::PENDING)->whereNotNull('opponent_id')->get() as $friendly) {
            try {
                if ($friendly->opponent === null) {
                    throw new \DomainException('no opponent');
                }
                Friendlies::accept($friendly, $friendly->opponent);
                Friendlies::notifyAssigned($friendly->opponent, $friendly->refresh());
                $accepted++;
            } catch (\DomainException) {
                $friendly->update(['status' => Friendly::CANCELLED]);
            }
        }

        return $accepted;
    }

    /**
     * Pary w grupie graczy: w każdej rundzie gracze z wolnym miejscem i najmniejszą liczbą sparingów, od najlepszego na
     * liście sezonu, każdy z rywalem, z którym w sezonie grał najmniej razy (13.12.2026), a przy remisie z najbliższym
     * na liście; ta sama para gra w kolejce najwyżej raz.
     *
     * @param  array<int, User>  $users
     * @param  array<int, int>|null  $rank  kolejność (domyślnie lista sezonu, w doborze puli tabela sparingów)
     */
    private static function pairUp(array $users, Matchday $matchday, ?array $rank = null): int
    {
        $rank ??= self::rank($matchday->season_id);
        usort($users, fn (User $a, User $b) => [$rank[$a->id] ?? PHP_INT_MAX, $a->id] <=> [$rank[$b->id] ?? PHP_INT_MAX, $b->id]);

        $created = 0;
        for ($level = 1; $level <= Friendlies::MAX_FRIENDLIES; $level++) {
            $queue = array_values(array_filter($users, fn (User $user) => Friendlies::activeFor($user->id, $matchday)->count() < $level
                && Friendlies::blocker($user, $matchday) === null));

            while (count($queue) > 1) {
                $first = array_shift($queue);
                $met = Friendlies::meetings($first->id, $matchday->season_id);
                $best = null;
                foreach ($queue as $index => $rival) {
                    if (! Friendlies::paired($first->id, $rival->id, $matchday)
                        && ($best === null || ($met[$rival->id] ?? 0) < ($met[$queue[$best]->id] ?? 0))) {
                        $best = $index;
                    }
                }
                if ($best !== null) {
                    $friendly = self::create($first, $queue[$best], $matchday);
                    if ($friendly) {
                        $created++;
                        Friendlies::notifyAssigned($first, $friendly);
                        Friendlies::notifyAssigned($queue[$best], $friendly);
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
        // Szybkość (24.12.2026): kolejność z tabel wszystkich lig (w Lidze podwórkowej kilkadziesiąt) leży w PageCache razem
        // z tabelami i odświeża się z nimi. W transakcji (losowania, rozliczenie) liczymy od nowa, jak Standings::for.
        if (DB::transactionLevel() > 0) {
            return self::computeRank($seasonId);
        }

        return PageCache::remember('friendlies:rank:'.$seasonId, fn (): array => self::computeRank($seasonId));
    }

    /** @return array<int, int> */
    private static function computeRank(int $seasonId): array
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

        // Najpierw boty z listy sezonu (od najlepszego), potem pauzujące boty spoza listy (13.12.2026), żeby zawsze był rywal.
        $botIds = [];
        foreach (self::teams($matchday->season_id) as $team) {
            if ($team->bot_id !== null && $team->user_id === null) {
                $botIds[] = (int) $team->bot_id;
            }
        }
        $botIds = [...$botIds, ...Bot::whereNotIn('id', SeasonTeam::where('season_id', $matchday->season_id)->whereNotNull('bot_id')->select('bot_id'))
            ->orderBy('sort_order')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all()];

        foreach ($botIds as $botId) {
            if (Friendly::where('matchday_id', $matchday->id)->where('challenger_id', $user->id)->where('opponent_bot_id', $botId)->whereIn('status', [Friendly::PENDING, Friendly::ACCEPTED])->exists()) {
                continue;
            }
            $theirs = Friendlies::botOpenSets($botId, $matchday)[0] ?? null;
            if ($theirs === null) {
                continue;
            }

            $friendly = Friendly::create([
                'matchday_id' => $matchday->id,
                'challenger_id' => $user->id,
                'opponent_bot_id' => $botId,
                'token' => Str::random(32),
                'challenger_set' => $mine,
                'opponent_set' => $theirs,
                'status' => Friendly::ACCEPTED,
                'origin' => Friendly::ORIGIN_POOL,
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
    public static function automatUsers(): array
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
            'origin' => Friendly::ORIGIN_POOL,
        ]);

        Automats::refresh($challenger->id, $matchday);
        Automats::refresh($opponent->id, $matchday);

        return $friendly;
    }
}
