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
 * Stan: percent (0-100), label (etap), status (queued | running | settled | done | failed), message (wynik albo błąd),
 * stage (klucz etapu), started (początek). settled (23.12.2026): punkty są już policzone i widoczne, liczy się reszta
 * (RecalcSteps). Panel pokazuje pasek i listę etapów (snapshot, partials/recalc-progress).
 */
final class RecalcProgress
{
    private const TTL = 3600;

    /** Etapy rozliczenia, po nich kroki z RecalcSteps::STEPS. */
    public const STAGES = ['points', 'matches', 'draws'];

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

    /** @return array{percent: int, label: string, status: string, message: string, at?: int, stage?: string, started?: int}|null */
    public static function get(int $matchdayId): ?array
    {
        return self::store()->get(self::key($matchdayId));
    }

    public static function set(int $matchdayId, int $percent, string $label, string $status = 'running', string $message = '', ?string $stage = null): void
    {
        $previous = self::get($matchdayId) ?? [];

        self::store()->put(self::key($matchdayId), [
            'percent' => max(0, min(100, $percent)),
            'label' => $label,
            'status' => $status,
            'message' => $message,
            'at' => time(),
            'stage' => $stage ?? $previous['stage'] ?? '',
            'started' => $previous['started'] ?? time(),
        ], self::TTL);
    }

    /**
     * Wszystkie etapy po kolei.
     *
     * @return list<string>
     */
    public static function stages(): array
    {
        return [...self::STAGES, ...RecalcSteps::STEPS];
    }

    /** Początek etapu: procent wynika z jego miejsca na liście. */
    public static function stage(int $matchdayId, string $stage): void
    {
        $stages = self::stages();
        $previous = self::get($matchdayId);
        $settled = ! in_array($stage, self::STAGES, true);

        self::set($matchdayId, 5 + (int) round(95 * (int) array_search($stage, $stages, true) / count($stages)), self::label($stage),
            $settled ? 'settled' : 'running', $settled ? ($previous['message'] ?? '') : '', $stage);
    }

    /** Punkty i mecze są zapisane i widoczne dla graczy, zostały kroki po rozliczeniu. */
    public static function settled(int $matchdayId, string $message): void
    {
        $previous = self::get($matchdayId);
        self::set($matchdayId, max(40, $previous['percent'] ?? 0), self::label(RecalcSteps::STEPS[0]), 'settled', $message);
    }

    /** Koniec: wynik rozliczenia i ewentualnie to, czego nie udało się dokończyć albo co znalazła kontrola. */
    public static function finish(int $matchdayId): void
    {
        $state = RecalcSteps::state($matchdayId);
        $message = self::get($matchdayId)['message'] ?? '';

        if (($state['pending'] ?? []) !== []) {
            $message .= ' '.__('Some statistics are not updated yet. The game will try again in a few minutes.');
        }
        if (($state['issues'] ?? []) !== []) {
            $message .= ' '.__('The check found differences. Details are on the dashboard.');
        }

        self::set($matchdayId, 100, __('Done'), 'done', trim($message));
    }

    public static function label(string $stage): string
    {
        return match ($stage) {
            'points' => __('Counting the points of players and teams'),
            'matches' => __('Settling the matches'),
            'draws' => __('Drawing next rounds'),
            default => RecalcSteps::label($stage),
        };
    }

    /** Czy przeliczenie trwa (także po odświeżeniu strony albo na drugim urządzeniu)? */
    public static function active(int $matchdayId): bool
    {
        return in_array(self::get($matchdayId)['status'] ?? null, ['queued', 'running', 'settled'], true);
    }

    /**
     * Wszystko do paska w panelu: stan z listą etapów (done | current | failed | todo) i czasem trwania.
     * Kroki po rozliczeniu, które długo nie dają znaku, dokończy matchday:resume, więc panel przestaje na nie czekać.
     *
     * @return array{percent: int, label: string, status: string, message: string, seconds: int, stalled: bool, stages: list<array{key: string, label: string, state: string}>}|null
     */
    public static function snapshot(int $matchdayId): ?array
    {
        $progress = self::get($matchdayId);
        if ($progress === null) {
            return null;
        }
        if ($progress['status'] === 'settled' && time() - (int) ($progress['at'] ?? time()) >= self::STALL_AFTER) {
            self::finish($matchdayId);
            $progress = self::get($matchdayId) ?? $progress;
        }

        $status = $progress['status'];
        $settled = in_array($status, ['settled', 'done'], true);
        $state = $settled ? RecalcSteps::state($matchdayId) : null;
        $all = self::stages();
        $current = array_search($progress['stage'] ?? '', $all, true);

        $stages = [];
        foreach ($all as $i => $key) {
            $isStep = $i >= count(self::STAGES);
            $stages[] = ['key' => $key, 'label' => self::label($key), 'state' => match (true) {
                $settled && ! $isStep => 'done',
                $settled && ! in_array($key, $state['pending'] ?? [], true) => $key === 'check' && ($state['issues'] ?? []) !== [] ? 'failed' : 'done',
                $status === 'done' => 'failed',
                $status === 'settled' && $i === $current => 'current',
                $settled => $current !== false && $i < $current ? 'failed' : 'todo',
                $status === 'queued' || $current === false => 'todo',
                $i === $current => $status === 'failed' ? 'failed' : 'current',
                default => $i < $current && $status !== 'failed' ? 'done' : 'todo',
            }];
        }

        return [
            'percent' => $progress['percent'],
            'label' => $progress['label'],
            'status' => $status,
            'message' => $progress['message'],
            'seconds' => max(0, (int) ($progress['at'] ?? 0) - (int) ($progress['started'] ?? 0)),
            'stalled' => self::stalled($matchdayId),
            'stages' => $stages,
        ];
    }

    /**
     * Stan „czeka w kolejce” na chwilę, zanim pojawi się wpis przeliczenia.
     *
     * @return array{percent: int, label: string, status: string, message: string, seconds: int, stalled: bool, stages: list<array{key: string, label: string, state: string}>}
     */
    public static function waiting(): array
    {
        return ['percent' => 2, 'label' => __('Waiting in the queue'), 'status' => 'queued', 'message' => '', 'seconds' => 0, 'stalled' => false,
            'stages' => array_map(fn (string $key) => ['key' => $key, 'label' => self::label($key), 'state' => 'todo'], self::stages())];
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

        self::forget($matchdayId);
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
        self::forget($matchdayId);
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
