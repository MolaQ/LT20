<?php

namespace App\Support;

use App\Actions\Seasons\AwardHallOfFame;
use App\Enums\MatchdayStatus;
use App\Models\Matchday;
use App\Models\Season;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Kroki po rozliczeniu kolejki (22.12.2026): Hall of Fame, Gwiazdy gry, statystyki, odznaki i kontrola poprawności.
 * Punkty i mecze są już zatwierdzone, a każdy krok liczy się osobno i można go bezpiecznie powtórzyć.
 *
 * Lista kroków do zrobienia zapisuje się razem z punktami (ta sama transakcja, matchdays.post_steps), więc przerwane
 * przeliczenie (błąd, limit czasu, restart serwera) zawsze zostawia ślad. Dokańcza je polecenie matchday:resume
 * (co 5 minut, do MAX_ATTEMPTS prób), a potem przycisk w powiadomieniach admina (AdminAlerts).
 */
final class RecalcSteps
{
    /** Kolejność ma znaczenie: odznaki czytają trofea z Hall of Fame i gole z Gwiazd gry. Proporzec: App\Support\Pennant (27.12.2026). */
    public const STEPS = ['hall_of_fame', 'stars', 'stats', 'badges', 'pennant', 'check'];

    /** Tyle razy próbujemy sami, potem czekamy na admina. */
    public const MAX_ATTEMPTS = 5;

    /** Po tylu sekundach niedokończone kroki uznajemy za przerwane (wcześniej mogą jeszcze czekać na workera). */
    public const STALE_AFTER = 120;

    /** Blokada: jedno przeliczenie kolejki naraz (wspólna z Jobs\RecalculateMatchday). */
    public const LOCK_SECONDS = 660;

    public static function lockKey(int $matchdayId): string
    {
        return 'recalculate-matchday:'.$matchdayId;
    }

    /** Wszystkie kroki do zrobienia (w transakcji rozliczenia kolejki). */
    public static function open(int $matchdayId): void
    {
        self::save($matchdayId, ['pending' => self::STEPS, 'attempts' => 0, 'error' => '', 'issues' => [], 'at' => time()]);
    }

    /**
     * Stan kroków kolejki albo null (jeszcze nierozliczona lub rozliczona przed 22.12.2026).
     *
     * @return array{pending: list<string>, attempts: int, error: string, issues: array<string, int>, at: int}|null
     */
    public static function state(int $matchdayId): ?array
    {
        $json = DB::table('matchdays')->where('id', $matchdayId)->value('post_steps');
        $state = is_string($json) ? json_decode($json, true) : null;

        return is_array($state) ? [
            'pending' => array_values(array_intersect(self::STEPS, $state['pending'] ?? [])),
            'attempts' => (int) ($state['attempts'] ?? 0),
            'error' => (string) ($state['error'] ?? ''),
            'issues' => array_map('intval', $state['issues'] ?? []),
            'at' => (int) ($state['at'] ?? 0),
        ] : null;
    }

    /**
     * Wykonuje brakujące kroki. Błąd jednego nie zatrzymuje pozostałych (oprócz odznak, które czekają na kroki,
     * z których korzystają). Wywołujący trzyma blokadę kolejki (lockKey).
     *
     * @param  (Closure(string): mixed)|null  $progress  etap do paska postępu (RecalcProgress)
     * @return bool czy wszystko jest policzone
     */
    public static function run(int $matchdayId, ?Closure $progress = null): bool
    {
        $state = self::state($matchdayId);
        $matchday = Matchday::find($matchdayId);

        if ($state === null || $state['pending'] === [] || $matchday?->season_id === null || $matchday->status !== MatchdayStatus::Played) {
            return true;
        }

        // Próba liczy się przed startem, więc także wtedy, gdy serwer zabije proces w trakcie.
        $state['attempts']++;
        $state['at'] = time();
        $state['error'] = '';
        self::save($matchdayId, $state);

        foreach ($state['pending'] as $step) {
            if ($step === 'badges' && array_intersect(['hall_of_fame', 'stars'], $state['pending']) !== []) {
                continue;
            }

            if ($progress !== null) {
                $progress($step);
            }

            try {
                if ($step === 'check') {
                    $state['issues'] = MatchdayCheck::issues($matchday);
                } else {
                    self::step($step, $matchday);
                }
                $state['pending'] = array_values(array_diff($state['pending'], [$step]));
            } catch (Throwable $e) {
                report($e);
                $state['error'] = self::label($step).': '.Str::limit($e->getMessage(), 200);
            }

            $state['at'] = time();
            self::save($matchdayId, $state);
        }

        return $state['pending'] === [];
    }

    /**
     * Dokończenie kroków z blokadą kolejki. False: coś się nie udało, null: inne przeliczenie tej kolejki trwa.
     *
     * @param  (Closure(string): mixed)|null  $progress
     */
    public static function resume(int $matchdayId, ?Closure $progress = null): ?bool
    {
        $lock = Cache::lock(self::lockKey($matchdayId), self::LOCK_SECONDS);
        if (! $lock->get()) {
            return null;
        }

        try {
            return self::run($matchdayId, $progress);
        } finally {
            $lock->release();
        }
    }

    /** Ponowna próba z przycisku admina: licznik prób od nowa. */
    public static function retry(int $matchdayId): bool
    {
        $state = self::state($matchdayId);
        if ($state !== null && $state['pending'] !== []) {
            self::save($matchdayId, ['attempts' => 0] + $state);
        }

        return self::resume($matchdayId) === true;
    }

    /** Harmonogram (matchday:resume): dokańcza przerwane kolejki. Zwraca liczbę dokończonych. */
    public static function resumeStale(): int
    {
        $done = 0;
        foreach (Matchday::whereNotNull('post_steps')->where('status', MatchdayStatus::Played->value)->pluck('id') as $id) {
            $state = self::state((int) $id);
            if ($state !== null && self::interrupted($state) && $state['attempts'] < self::MAX_ATTEMPTS && self::resume((int) $id) === true) {
                $done++;
            }
        }

        return $done;
    }

    /**
     * Czy kroki zostały przerwane (a nie tylko czekają na workera albo właśnie się liczą)?
     *
     * @param  array{pending: list<string>, attempts: int, error: string, issues: array<string, int>, at: int}  $state
     */
    public static function interrupted(array $state): bool
    {
        return $state['pending'] !== [] && time() - $state['at'] >= self::STALE_AFTER;
    }

    public static function label(string $step): string
    {
        return match ($step) {
            'hall_of_fame' => __('Updating Hall of Fame'),
            'stars' => __('Updating Game stars'),
            'stats' => __('Updating player statistics'),
            'badges' => __('Updating badges'),
            'pennant' => __('Updating the Blue pennant'),
            default => __('Checking the results'),
        };
    }

    private static function step(string $step, Matchday $matchday): void
    {
        $seasonId = (int) $matchday->season_id;

        match ($step) {
            'hall_of_fame' => app(AwardHallOfFame::class)->handle(Season::findOrFail($seasonId)),
            'stars' => GameStars::rebuild($seasonId),
            'stats' => self::stats($seasonId),
            'badges' => DB::transaction(fn () => Badges::rebuild($matchday)),
            'pennant' => Pennant::rebuild(Season::findOrFail($seasonId)),
            default => null,
        };
    }

    /** Statystyki sezonu graczy z góry, żeby nie czekał na nie pierwszy gracz na /tips. */
    private static function stats(int $seasonId): void
    {
        SeasonArchive::forget($seasonId);
        PlayerStats::warm($seasonId);
    }

    /** @param  array<string, mixed>  $state */
    private static function save(int $matchdayId, array $state): void
    {
        DB::table('matchdays')->where('id', $matchdayId)->update(['post_steps' => json_encode($state)]);
    }
}
