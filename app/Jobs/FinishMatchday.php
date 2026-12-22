<?php

namespace App\Jobs;

use App\Support\RecalcSteps;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Drugie zadanie przeliczenia kolejki (22.12.2026): Hall of Fame, Gwiazdy gry, statystyki, odznaki i kontrola poprawności
 * (Support\RecalcSteps), gdy punkty i mecze są już widoczne dla graczy. Nieudane kroki ponawia matchday:resume.
 */
class FinishMatchday implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $matchdayId) {}

    public function handle(): void
    {
        RecalcSteps::resume($this->matchdayId);
    }
}
