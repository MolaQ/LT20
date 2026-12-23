<?php

namespace App\Support;

use App\Actions\Seasons\AwardHallOfFame;
use App\Enums\PlayerStatus;
use App\Models\DesignatedPlayer;
use App\Models\LechPlayer;
use App\Models\LechPlayerDeparture;
use App\Models\Season;
use App\Models\User;
use App\Notifications\PushMessage;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Odejścia zawodników z Lecha (19.12.2026, decyzja MolaQ). Zawodnik, który odszedł (sprzedaż, koniec kariery itd.),
 * zamyka pobyt: doświadczenie zebrane w tym pobycie w klubie gracza (albo bota) trafia do Hall of Fame jako „Weterani”
 * (1 punkt doświadczenia = 1 punkt HoF, bez mnożnika), w sezonie, który trwał w chwili odejścia. Po powrocie zawodnik
 * zbiera doświadczenie od zera, a przy kolejnym odejściu dopisujemy następną porcję.
 *
 * Pobyt to kolejki z gwizdkiem od poprzedniego odejścia (włącznie) do tego odejścia (bez). Historia wystawień zostaje
 * nietknięta: „wyzerowanie” oznacza tylko, że doświadczenie do remisów w pucharach i przy wyborze składu liczy się
 * z bieżącego pobytu (self::currentStint). Punkty „Weteranów” liczy AwardHallOfFame z wpisów lech_player_departures,
 * więc przeliczenie sezonu ich nie gubi, a cofnięcie odejścia (pomyłka w panelu) zabiera je razem z wpisem.
 */
final class Departures
{
    /** Rodzaj wpisu Hall of Fame (hall_of_fame_awards.kind) i klucz kolumny w rankingu. */
    public const KIND = 'veterans';

    /** @var array<int, list<CarbonInterface>>|null lech_player_id => chwile odejść rosnąco */
    private static ?array $dates = null;

    /** @return array<int, list<CarbonInterface>> */
    public static function dates(): array
    {
        if (self::$dates === null) {
            self::$dates = [];

            if (Schema::hasTable('lech_player_departures')) {
                foreach (LechPlayerDeparture::orderBy('departed_at')->get(['lech_player_id', 'departed_at']) as $row) {
                    self::$dates[$row->lech_player_id][] = $row->departed_at;
                }
            }
        }

        return self::$dates;
    }

    public static function forget(): void
    {
        self::$dates = null;
    }

    /**
     * Zawęża zapytanie o wystawienia (designated_players złączone z matchdays) do bieżącego pobytu każdego zawodnika
     * w chwili $at: dla zawodnika z odejściem przed $at liczą się tylko kolejki z gwizdkiem od ostatniego takiego odejścia.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function currentStint(Builder $query, ?CarbonInterface $at = null): Builder
    {
        $at ??= now();

        foreach (self::dates() as $playerId => $dates) {
            $start = null;
            foreach ($dates as $date) {
                if ($date->lte($at)) {
                    $start = $date;
                }
            }

            if ($start !== null) {
                $query->where(fn ($q) => $q->where('designated_players.lech_player_id', '!=', $playerId)
                    ->orWhere('matchdays.kickoff_at', '>=', $start));
            }
        }

        return $query;
    }

    /**
     * Doświadczenie z pobytu zakończonego odejściem, według klubów: klucz klubu ('u{id}' / 'b{id}') => punkty.
     *
     * @return array<string, float>
     */
    public static function stintExperience(LechPlayerDeparture $departure): array
    {
        $previous = LechPlayerDeparture::where('lech_player_id', $departure->lech_player_id)
            ->where('departed_at', '<', $departure->departed_at)
            ->max('departed_at');

        $rows = DesignatedPlayer::query()
            ->join('matchdays', 'matchdays.id', '=', 'designated_players.matchday_id')
            ->where('designated_players.lech_player_id', $departure->lech_player_id)
            ->where('designated_players.counted', true)
            ->where('matchdays.kickoff_at', '<', $departure->departed_at)
            ->when($previous !== null, fn ($q) => $q->where('matchdays.kickoff_at', '>=', $previous))
            ->groupBy('designated_players.user_id', 'designated_players.bot_id')
            ->selectRaw('designated_players.user_id, designated_players.bot_id, SUM(designated_players.experience * designated_players.matches) as total')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $total = round((float) $row->getAttribute('total'), 1);

            if ($total > 0) {
                $out[Squad::clubKey($row->user_id, $row->bot_id)] = $total;
            }
        }

        return $out;
    }

    /**
     * Wiersze Hall of Fame „Weterani” sezonu (dla AwardHallOfFame): po jednym na klub i odejście.
     *
     * @return list<array<string, mixed>>
     */
    public static function awards(Season $season): array
    {
        if (! Schema::hasTable('lech_player_departures')) {
            return [];
        }

        $rows = [];
        $now = now();

        foreach (LechPlayerDeparture::with('player:id,name')->where('season_id', $season->id)->orderBy('departed_at')->get() as $departure) {
            foreach (self::stintExperience($departure) as $club => $points) {
                $rows[] = [
                    'season_id' => $season->id,
                    'competition_id' => null,
                    'season_team_id' => null,
                    'user_id' => $club[0] === 'u' ? (int) substr($club, 1) : null,
                    'bot_id' => $club[0] === 'b' ? (int) substr($club, 1) : null,
                    'kind' => self::KIND,
                    'trophy' => null,
                    'points' => $points,
                    'meta' => json_encode(['departure_id' => $departure->id, 'player_id' => $departure->lech_player_id, 'player' => $departure->player?->name]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        return $rows;
    }

    /**
     * Odejście zawodnika: wpis odejścia (sezon bieżący, a bez trwającego ostatni), status „odszedł”, przeliczenie
     * Hall of Fame sezonu i powiadomienie push dla graczy, którym doświadczenie trafiło do HoF.
     */
    public static function depart(LechPlayer $player, ?string $note = null, ?CarbonInterface $at = null): LechPlayerDeparture
    {
        $season = Season::current() ?? Season::orderByDesc('number')->first();

        $departure = DB::transaction(function () use ($player, $note, $at, $season): LechPlayerDeparture {
            $departure = LechPlayerDeparture::create([
                'lech_player_id' => $player->id,
                'season_id' => $season?->id,
                'departed_at' => $at ?? now(),
                'note' => filled($note) ? $note : null,
            ]);

            $player->update(['status' => PlayerStatus::Departed, 'status_note' => filled($note) ? $note : null, 'returns_on' => null]);

            return $departure;
        });

        self::forget();
        self::recount($season);
        self::notify($departure, $player);

        return $departure;
    }

    /**
     * Cofnięcie ostatniego odejścia (pomyłka albo transfer, który nie doszedł do skutku): wpis znika razem z punktami
     * „Weteranów”, zawodnik wraca na „dostępny” z doświadczeniem z poprzedniego pobytu. Z $author i $message każdy gracz,
     * któremu zabieramy punkty, dostaje od gry wiadomość z wyjaśnieniem (Messages, z pushem; 23.12.2026).
     * Zwraca liczbę powiadomionych graczy albo null, gdy zawodnik nie ma odejścia.
     */
    public static function undo(LechPlayer $player, ?User $author = null, ?string $message = null): ?int
    {
        $departure = LechPlayerDeparture::where('lech_player_id', $player->id)->orderByDesc('departed_at')->first();

        if ($departure === null) {
            return null;
        }

        $season = $departure->season;
        $userIds = [];
        foreach (array_keys(self::stintExperience($departure)) as $club) {
            if ($club[0] === 'u') {
                $userIds[] = (int) substr($club, 1);
            }
        }

        DB::transaction(function () use ($departure, $player): void {
            $departure->delete();
            $player->update(['status' => PlayerStatus::Available, 'status_note' => null, 'returns_on' => null]);
        });

        self::forget();
        self::recount($season);

        if ($author === null || blank($message)) {
            return 0;
        }

        $subject = __(':player does not leave :club after all', ['player' => $player->name]);
        $sent = 0;

        foreach (User::whereIn('id', $userIds)->get() as $user) {
            try {
                Messages::startByAdmin($author, $user, is_string($subject) ? $subject : $player->name, (string) $message);
                $sent++;
            } catch (Throwable $e) {
                // Błąd jednej wiadomości nie może zatrzymać cofnięcia.
                report($e);
            }
        }

        return $sent;
    }

    /**
     * Niedostępni z datą powrotu, która już minęła, wracają na „dostępny” (harmonogram co godzinę).
     * Zwraca liczbę zawodników, którzy wrócili.
     */
    public static function returnDue(): int
    {
        $count = 0;

        LechPlayer::where('status', PlayerStatus::Unavailable->value)
            ->whereNotNull('returns_on')
            ->whereDate('returns_on', '<=', now()->toDateString())
            ->get()
            ->each(function (LechPlayer $player) use (&$count): void {
                $player->update(['status' => PlayerStatus::Available, 'status_note' => null, 'returns_on' => null]);
                Audit::log('lech_player.status', null, ['status' => PlayerStatus::Unavailable->label()], ['status' => PlayerStatus::Available->label()], $player->name);
                $count++;
            });

        return $count;
    }

    /** Punkty „Weteranów” klubu z jednego odejścia (np. do komunikatu w panelu). */
    public static function total(LechPlayerDeparture $departure): float
    {
        return round(array_sum(self::stintExperience($departure)), 1);
    }

    private static function recount(?Season $season): void
    {
        if ($season !== null) {
            app(AwardHallOfFame::class)->handle($season);
        }
    }

    /** Push „zawodnik odszedł, X pkt doświadczenia trafiło do Twojej Hall of Fame” (rodzaj „lineup”). */
    private static function notify(LechPlayerDeparture $departure, LechPlayer $player): void
    {
        if (! Push::enabled()) {
            return;
        }

        $points = [];
        foreach (self::stintExperience($departure) as $club => $value) {
            if ($club[0] === 'u') {
                $points[(int) substr($club, 1)] = $value;
            }
        }

        foreach (User::whereIn('id', array_keys($points))->get() as $user) {
            try {
                if ($user->wantsPush('lineup') && $user->pushSubscriptions()->exists()) {
                    $user->notify((new PushMessage(
                        ':player left Lech',
                        ':points experience points of :player went to your Hall of Fame (Veterans).',
                        route('hall-of-fame'),
                        'departure-'.$departure->id,
                        ['player' => $player->name],
                        ['player' => $player->name, 'points' => HallOfFame::format($points[$user->id])],
                    ))->locale($user->locale ?: config('app.locale')));
                }
            } catch (Throwable $e) {
                // Błąd powiadomienia nie może zatrzymać zmiany w panelu.
                report($e);
            }
        }
    }
}
