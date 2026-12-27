<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\Tip;
use App\Models\User;
use App\Notifications\PushMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Powiadomienia push o kolejkach: typowanie otwarte, przypomnienie dzień przed meczem i przed pierwszym gwizdkiem (tylko kto nie typował),
 * wynik z punktami gracza i „rywal już typował”. Każde idzie raz (znaczniki push_*_at na kolejce), tylko do graczy
 * z listy sezonu, którzy włączyli powiadomienia w przeglądarce i nie wyłączyli tego rodzaju (users.push_prefs).
 * Bez kluczy VAPID (config/webpush.php) nic nie jest wysyłane.
 */
final class Push
{
    /** Rodzaje powiadomień (klucze users.push_prefs). */
    public const KINDS = ['open', 'eve', 'reminder', 'lineup', 'results', 'rival', 'friendly', 'message', 'live', 'schedule'];

    /** „Typowanie otwarte” najwyżej tyle dni przed meczem (dalsze kolejki czekają). */
    public const OPEN_DAYS = 7;

    /** Przypomnienie dzień przed meczem: tyle godzin przed pierwszym gwizdkiem. */
    public const EVE_HOURS = 24;

    /** Przypomnienie tyle minut przed pierwszym gwizdkiem. */
    public const REMINDER_MINUTES = 120;

    public static function enabled(): bool
    {
        return filled(config('webpush.vapid.public_key')) && filled(config('webpush.vapid.private_key'));
    }

    /** Harmonogram (co 5 minut): otwarcie i przypomnienie dla najbliższej kolejki bieżącego sezonu. */
    public static function tick(): int
    {
        $season = Season::current();
        if (! self::enabled() || ! $season) {
            return 0;
        }

        $next = Matchday::where('season_id', $season->id)
            ->where('status', MatchdayStatus::Planned->value)
            ->where('is_draft', false)
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '>', now())
            ->orderBy('kickoff_at')
            ->first();

        $kickoff = $next?->kickoff_at;

        if (! $next || ! $kickoff || blank($next->opponent)) {
            return 0;
        }

        $sent = 0;

        if ($next->push_open_at === null && $kickoff->lte(now()->addDays(self::OPEN_DAYS))) {
            $next->forceFill(['push_open_at' => now()])->save();
            $sent += self::open($next);
        }

        // Dzień przed meczem. Gdy kolejka ruszyła później i do gwizdka jest mniej niż do ostatniego wezwania, wystarczy to drugie.
        if ($next->push_eve_at === null && $kickoff->lte(now()->addHours(self::EVE_HOURS))) {
            $next->forceFill(['push_eve_at' => now()])->save();
            if ($kickoff->gt(now()->addMinutes(self::REMINDER_MINUTES))) {
                $sent += self::eve($next);
            }
        }

        if ($next->push_reminder_at === null && $kickoff->lte(now()->addMinutes(self::REMINDER_MINUTES))) {
            $next->forceFill(['push_reminder_at' => now()])->save();
            $sent += self::reminder($next);
            $sent += self::lineup($next);
        }

        return $sent;
    }

    public static function open(Matchday $matchday): int
    {
        return self::send(self::wanting(self::recipients($matchday)->get(), 'open'), fn () => new PushMessage(
            'Matchday :number: tipping is open',
            ':fixture, :date. Make your tip!',
            route('tips'),
            'matchday-'.$matchday->id,
            ['number' => $matchday->number],
            ['fixture' => $matchday->fixture, 'date' => $matchday->kickoff_at?->translatedFormat('D j.m, H:i') ?? ''],
        ));
    }

    /** Dzień przed meczem, tylko do graczy bez typu. */
    public static function eve(Matchday $matchday): int
    {
        $users = self::wanting(self::playing(self::recipients($matchday))
            ->whereNotIn('id', Tip::where('matchday_id', $matchday->id)->select('user_id'))
            ->get(), 'eve');
        self::remember($matchday, $users, 'eve');

        return self::send($users, fn () => new PushMessage(
            'Matchday :number tomorrow',
            ':fixture, :date. You have not tipped yet: it takes a minute.',
            route('tips'),
            'matchday-'.$matchday->id,
            ['number' => $matchday->number],
            ['fixture' => $matchday->fixture, 'date' => $matchday->kickoff_at?->translatedFormat('D j.m, H:i') ?? ''],
        ));
    }

    public static function reminder(Matchday $matchday): int
    {
        $users = self::wanting(self::playing(self::recipients($matchday))
            ->whereNotIn('id', Tip::where('matchday_id', $matchday->id)->select('user_id'))
            ->get(), 'reminder');
        self::remember($matchday, $users, 'reminder');

        return self::send($users, fn () => new PushMessage(
            'Last call: matchday :number',
            'Tipping closes at :time (:fixture). You have not tipped yet.',
            route('tips'),
            'matchday-'.$matchday->id,
            ['number' => $matchday->number],
            ['time' => $matchday->kickoff_at?->format('H:i') ?? '', 'fixture' => $matchday->fixture],
        ));
    }

    /** Razem z ostatnim wezwaniem: gracze z typem, którym brakuje składu albo odpowiedzi na pytania (App\Support\Unfinished). */
    public static function lineup(Matchday $matchday): int
    {
        $users = self::wanting(self::playing(self::recipients($matchday))
            ->whereIn('id', Tip::where('matchday_id', $matchday->id)->select('user_id'))
            ->get(), 'lineup');
        $missing = [];
        foreach ($users as $user) {
            $missing[$user->id] = Unfinished::for($user->id, $matchday);
        }
        $users = $users->filter(fn (User $user) => $missing[$user->id] !== [])->values();

        return self::send($users, fn (User $user) => new PushMessage(
            'You have a tip, but something is missing',
            ':missing. Tipping closes at :time.',
            route('tips'),
            'lineup-'.$matchday->id,
            [],
            ['missing' => Unfinished::sentence($missing[$user->id]), 'time' => $matchday->kickoff_at?->format('H:i') ?? ''],
        ));
    }

    /**
     * Zawodnicy zdjęci ze składu, bo nie zregenerują się na gwizdek kolejki (Squad::dropResting, 23.12.2026): jeden push
     * na gracza z nazwiskami, żeby zdążył wybrać zmiennika. Rodzaj „lineup” (skład i pytania).
     *
     * @param  array<array-key, array<array-key, string>>  $byUser  user_id => nazwiska zdjętych zawodników
     */
    public static function droppedResting(Matchday $matchday, array $byUser): int
    {
        if (! self::enabled() || $byUser === []) {
            return 0;
        }

        $users = self::wanting(User::query()->whereHas('pushSubscriptions')->whereIn('id', array_keys($byUser))->get(), 'lineup');

        return self::send($users, function (User $user) use ($matchday, $byUser) {
            $names = $byUser[$user->id] ?? [];
            $many = count($names) > 1;

            return new PushMessage(
                $many ? 'Players dropped out of your squad' : 'A player dropped out of your squad',
                $many
                    ? ':players will not recover in time for :fixture and dropped out of your squad. Pick replacements.'
                    : ':players will not recover in time for :fixture and dropped out of your squad. Pick a replacement.',
                route('tips'),
                'dropped-'.$matchday->id,
                [],
                ['players' => implode(', ', $names), 'fixture' => $matchday->fixture],
            );
        });
    }

    /** Po pierwszym przeliczeniu kolejki: wynik i punkty gracza (za typ i bonusy). */
    public static function results(Matchday $matchday): int
    {
        if (! self::enabled() || $matchday->push_results_at !== null || $matchday->lech_goals === null) {
            return 0;
        }

        $matchday->forceFill(['push_results_at' => now()])->save();
        $score = $matchday->is_home
            ? 'Lech Poznań '.$matchday->lech_goals.':'.$matchday->opponent_goals.' '.$matchday->opponent
            : $matchday->opponent.' '.$matchday->opponent_goals.':'.$matchday->lech_goals.' Lech Poznań';

        $users = self::wanting(self::recipients($matchday)->get(), 'results');
        $scores = TeamScore::where('matchday_id', $matchday->id)->whereIn('user_id', $users->pluck('id'))->get()->keyBy('user_id');

        return self::send($users, function (User $user) use ($matchday, $score, $scores) {
            $row = $scores->get($user->id);
            $points = $row ? (int) $row->tip_points : 0;
            $bonus = $row ? (int) $row->offense_bonus + (int) $row->defense_bonus : 0;

            // Bez typu i seria od 3 kolejek: ostrzeżenie „kartki” zamiast zwykłego wyniku (premium jest chronione).
            if (! ($row && $row->has_tip)) {
                $streak = Inactivity::streak($user);
                if ($streak >= 3 && ! Premium::isActive($user)) {
                    return new PushMessage(
                        ':count matchdays without a tip',
                        $streak >= Inactivity::LIMIT - 1
                            ? 'Last chance! One more matchday without a tip and from the next season a bot takes over your team.'
                            : ':left more and from the next season a bot takes over your team. Tip the next matchday!',
                        route('tips'),
                        'inactivity-'.$matchday->id,
                        ['count' => $streak],
                        ['left' => Inactivity::LIMIT - $streak],
                    );
                }
            }

            return new PushMessage(
                'Matchday :number settled',
                $row && $row->has_tip ? ':score. Your tip: :points pts, bonus :bonus.' : ':score. You did not tip this time.',
                route('results'),
                'results-'.$matchday->id,
                ['number' => $matchday->number],
                ['score' => $score, 'points' => $points, 'bonus' => $bonus],
            );
        });
    }

    /**
     * Na żywo (08.12.2026, App\Support\LiveFeed): gol w pojedynku albo utracony bonus trafia do graczy z tego pojedynku,
     * tylko gdy sami włączyli rodzaj „live” (domyślnie wyłączony). Tag pojedynku: kolejne zdarzenie zastępuje poprzednie.
     *
     * @param  list<array<string, mixed>>  $events
     */
    public static function liveEvents(Matchday $matchday, array $events): int
    {
        $userIds = [];
        foreach ($events as $event) {
            foreach ((array) ($event['users'] ?? []) as $userId) {
                $userIds[(int) $userId][] = $event;
            }
        }
        if (! self::enabled() || $userIds === []) {
            return 0;
        }
        $users = self::wanting(self::recipients($matchday)->whereKey(array_keys($userIds))->get(), 'live');
        $sent = 0;
        foreach ($users as $user) {
            foreach ($userIds[$user->id] as $event) {
                $sent += self::send(collect([$user]), fn () => new PushMessage(
                    (string) $event['title'],
                    (string) ($event['text'] ?? ''),
                    Modules::enabled(Modules::LIVE_STUDIO) ? route('live-studio') : route('my-live'),
                    'live-'.$matchday->id.'-'.($event['fixture'] ?? 0),
                ));
            }
        }

        return $sent;
    }

    /** Pierwszy typ gracza w kolejce: jego rywal w lidze (gracz, nie bot), który jeszcze nie typował, dostaje sygnał. */
    public static function rivalTipped(User $user, Matchday $matchday): int
    {
        if (! self::enabled()) {
            return 0;
        }

        $rival = LeagueRival::team($user, $matchday)?->user;

        if (! $rival instanceof User || Tip::where('matchday_id', $matchday->id)->where('user_id', $rival->id)->exists()) {
            return 0;
        }

        $users = self::wanting(self::playing(self::recipients($matchday))->whereKey($rival->id)->get(), 'rival');

        return self::send($users, fn () => new PushMessage(
            'Your rival has tipped',
            ':team has already tipped matchday :number. Your turn!',
            route('tips'),
            'rival-'.$matchday->id,
            [],
            ['team' => $user->team_name ?: $user->name, 'number' => $matchday->number],
            $user->id,
        ));
    }

    /** Trofeum pory roku (27.12.2026): zdobywca dostaje sygnał z linkiem do swojej gabloty (YearSeasons::announce). */
    public static function seasonTrophy(User $user, string $trophy, string $period, int $points, string $key): int
    {
        if (! self::enabled() || ! $user->pushSubscriptions()->exists()) {
            return 0;
        }

        return self::send(collect([$user]), fn () => new PushMessage(
            'You won the :trophy trophy!',
            'The most points for your tips in :period: :points pts. The trophy is in your trophy cabinet.',
            route('team.show', ['user' => $user->id]),
            'season-trophy-'.str_replace(' ', '-', $key),
            ['trophy' => $trophy],
            ['period' => $period, 'points' => $points],
            $user->id,
        ));
    }

    /**
     * Gracze z listy sezonu kolejki, z subskrypcją push.
     *
     * @return Builder<User>
     */
    private static function recipients(Matchday $matchday): Builder
    {
        return User::query()
            ->whereHas('pushSubscriptions')
            ->whereIn('id', SeasonTeam::where('season_id', $matchday->season_id)->whereNotNull('user_id')->select('user_id'));
    }

    /**
     * Zachęty do typowania (dzień przed, ostatni dzwonek, braki w składzie, rywal) tylko dla graczy z prawem gry
     * (2.4.121): konto z rolą, bez bana i bez roli „nieaktywny”, tak jak przypomnienie mailem (App\Support\EveMail).
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    private static function playing(Builder $query): Builder
    {
        return $query->whereHas('roles')->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', Players::BLOCKING_ROLES));
    }

    /**
     * Zapis, kto dostał przypomnienie o braku typu (matchday_push_reminders), do statystyk skuteczności.
     *
     * @param  Collection<int, User>  $users
     */
    private static function remember(Matchday $matchday, Collection $users, string $kind): void
    {
        if ($users->isEmpty()) {
            return;
        }
        try {
            $now = now();
            foreach ($users->chunk(500) as $chunk) {
                DB::table('matchday_push_reminders')->insertOrIgnore($chunk->map(fn (User $user) => [
                    'matchday_id' => $matchday->id, 'user_id' => $user->id, 'kind' => $kind, 'sent_at' => $now,
                ])->values()->all());
            }
        } catch (Throwable $e) {
            // Statystyka nie może zatrzymać przypomnienia.
            report($e);
        }
    }

    /**
     * Tylko ci, którzy nie wyłączyli tego rodzaju (users.push_prefs, domyślnie wszystko włączone).
     *
     * @param  Collection<int, User>  $users
     * @return Collection<int, User>
     */
    private static function wanting(Collection $users, string $kind): Collection
    {
        return $users->filter(fn (User $user) => $user->wantsPush($kind))->values();
    }

    /**
     * Wysyła każdemu jego powiadomienie, w jego języku (kolejka zadań, więc strona nie czeka).
     *
     * @param  Collection<int, User>  $users
     * @param  callable(User): PushMessage  $message
     */
    private static function send(Collection $users, callable $message): int
    {
        foreach ($users as $user) {
            // Błąd powiadomienia nie może zatrzymać typowania ani przeliczenia: tylko trafia do logów.
            try {
                $user->notify($message($user)->locale($user->locale ?: config('app.locale')));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $users->count();
    }
}
