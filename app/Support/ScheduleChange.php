<?php

namespace App\Support;

use App\Enums\MatchdayStatus;
use App\Models\Matchday;
use App\Models\SeasonTeam;
use App\Models\User;
use App\Notifications\PushMessage;
use App\Notifications\ScheduleChanged;
use Throwable;

/**
 * Zmiana w kolejce meczów (19.12.2026): nowa data lub godzina meczu albo nowy numer kolejki (Season::reorderMatchdays).
 * Zmienione kolejki zbieramy w trakcie żądania i po jego zakończeniu wysyłamy jedno powiadomienie na sezon:
 * push (rodzaj „schedule”, users.push_prefs) i mail do graczy, którzy chcą maili o kolejkach (users.email_reminder_hours > 0).
 * Tylko opublikowane, zaplanowane kolejki z rywalem i terminem w przyszłości (szkic gracze jeszcze nie widzą).
 */
final class ScheduleChange
{
    /** @var array<int, array<int, true>> id sezonu => [id kolejki => true] */
    private static array $pending = [];

    /** Aplikacja (spl_object_id), w której zarejestrowano wysyłkę po żądaniu: w testach i workerach aplikacja bywa nowa. */
    private static ?int $registeredFor = null;

    public static function touched(Matchday $matchday): void
    {
        if ($matchday->is_draft || $matchday->status !== MatchdayStatus::Planned || ! $matchday->isUpcoming() || blank($matchday->opponent)) {
            return;
        }

        self::$pending[(int) $matchday->season_id][(int) $matchday->id] = true;

        if (self::$registeredFor !== spl_object_id(app())) {
            self::$registeredFor = spl_object_id(app());
            app()->terminating(fn () => self::flush());
        }
    }

    /** Wysyła zebrane zmiany (wywoływane po zakończeniu żądania). */
    public static function flush(): int
    {
        $pending = self::$pending;
        self::$pending = [];
        $sent = 0;

        foreach ($pending as $seasonId => $ids) {
            $matchdays = Matchday::whereKey(array_keys($ids))->orderBy('number')->get()->filter(fn (Matchday $m) => $m->isOpenForTips())->values();

            if ($matchdays->isEmpty()) {
                continue;
            }

            $list = $matchdays->map(fn (Matchday $m) => __('Matchday :number: :fixture, :date', [
                'number' => $m->number,
                'fixture' => $m->fixture,
                'date' => $m->kickoff_at?->translatedFormat('D j.m, H:i') ?? '',
            ]))->implode('; ');

            $players = User::query()->whereIn('id', SeasonTeam::where('season_id', $seasonId)->whereNotNull('user_id')->select('user_id'))->get();

            foreach ($players as $user) {
                try {
                    if (Push::enabled() && $user->wantsPush('schedule') && $user->pushSubscriptions()->exists()) {
                        $user->notify((new PushMessage('Match schedule changed', ':list. Your tips and squads stay with their matches.', route('tips'), 'schedule-'.$seasonId, [], ['list' => $list]))
                            ->locale($user->locale ?: config('app.locale')));
                        $sent++;
                    }

                    if ((int) $user->email_reminder_hours > 0 && filled($user->email)) {
                        $user->notify((new ScheduleChanged(array_values($matchdays->all())))->locale($user->locale ?: config('app.locale')));
                    }
                } catch (Throwable $e) {
                    // Błąd powiadomienia nie może zatrzymać zmiany w panelu: tylko trafia do logów.
                    report($e);
                }
            }
        }

        return $sent;
    }
}
