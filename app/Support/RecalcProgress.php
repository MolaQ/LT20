<?php

namespace App\Support;

use App\Jobs\RecalculateMatchday;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Postęp przeliczenia kolejki w tle (pasek postępu w panelu admina). Zapis w cache, bo zadanie działa
 * w innym procesie niż strona (queue:work albo cron na hostingu współdzielonym).
 *
 * Stan: percent (0-100), label (etap), status (queued | running | done | failed), message (wynik albo błąd).
 */
final class RecalcProgress
{
    private const TTL = 3600;

    /** Po tylu sekundach w kolejce panel proponuje przeliczenie od razu, bez workera (13.12.2026). */
    public const STALL_AFTER = 90;

    /** Przeliczenie bez znaku życia tak długo zostało przerwane (blokada kolejki już wygasła), można zacząć od nowa. */
    public const DEAD_AFTER = RecalcSteps::LOCK_SECONDS + 30;

    /**
     * Magazyn plikowy, a nie domyślny: przeliczenie działa w transakcji bazy, więc wpisy do cache w bazie
     * byłyby widoczne dopiero po jej końcu i pasek stałby w miejscu.
     */
    private static function store(): Repository
    {
        return Cache::store(config('cache.stores.file') ? 'file' : null);
    }

    /** @return array{percent: int, label: string, status: string, message: string, at?: int}|null */
    public static function get(int $matchdayId): ?array
    {
        return self::store()->get(self::key($matchdayId));
    }

    public static function set(int $matchdayId, int $percent, string $label, string $status = 'running', string $message = ''): void
    {
        self::store()->put(self::key($matchdayId), [
            'percent' => max(0, min(100, $percent)),
            'label' => $label,
            'status' => $status,
            'message' => $message,
            'at' => time(),
        ], self::TTL);
    }

    /**
     * Zadanie czeka w kolejce dłużej niż STALL_AFTER: worker albo cron na serwerze nie działa (13.12.2026, kolejka 6
     * stała na „Czeka w kolejce”) albo przeliczenie zostało przerwane w trakcie (serwer zabił proces, 22.12.2026).
     * Panel pokazuje wtedy przycisk przeliczenia od razu (runNow).
     */
    public static function stalled(int $matchdayId): bool
    {
        $progress = self::get($matchdayId);

        $silent = time() - (int) ($progress['at'] ?? time());

        return match ($progress['status'] ?? null) {
            'queued' => $silent >= self::STALL_AFTER,
            'running' => $silent >= self::DEAD_AFTER,
            default => false,
        };
    }

    /**
     * Przeliczenie od razu, w tym żądaniu, bez workera kolejki. To samo zadanie co w kolejce (z blokadą w
     * RecalculateMatchday), więc gdy worker jednak ruszy, nie przeliczy kolejki równolegle.
     */
    public static function runNow(int $matchdayId): void
    {
        @set_time_limit(900);
        ignore_user_abort(true);

        self::set($matchdayId, 3, __('Recalculating without the queue'));

        try {
            $job = new RecalculateMatchday($matchdayId);
            $job->inline = true;
            app()->call([$job, 'handle']);
        } catch (Throwable $e) {
            report($e);
            self::set($matchdayId, 100, __('Stopped'), 'failed', __('Recalculation failed. Details are in the logs.'));
        }
    }

    /** Wysyła przeliczenie kolejki do kolejki zadań. Przy QUEUE_CONNECTION=sync kończy się od razu. */
    public static function start(int $matchdayId): void
    {
        self::set($matchdayId, 2, __('Waiting in the queue'), 'queued');

        Bus::batch([new RecalculateMatchday($matchdayId)])
            ->name('recalculate-matchday-'.$matchdayId)
            ->allowFailures()
            ->dispatch();
    }

    public static function forget(int $matchdayId): void
    {
        self::store()->forget(self::key($matchdayId));
    }

    private static function key(int $matchdayId): string
    {
        return 'recalc-progress:'.$matchdayId;
    }
}
