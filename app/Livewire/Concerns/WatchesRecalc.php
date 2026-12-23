<?php

namespace App\Livewire\Concerns;

use App\Support\RecalcProgress;
use Livewire\Attributes\Computed;

/**
 * Pasek postępu przeliczenia kolejki na żywo (23.12.2026): wspólny dla protokołu meczu i kreatora kolejki
 * (partials/recalc-progress). Pasek pokazuje się też po odświeżeniu strony, a po zakończeniu zostaje lista etapów z wynikiem.
 */
trait WatchesRecalc
{
    /** Przeliczenie kolejki w tle trwa (pasek postępu, wire:poll). */
    public bool $recalcRunning = false;

    /** @var array<string, mixed>|null ostatnie zakończone przeliczenie na tej stronie (RecalcProgress::snapshot) */
    public ?array $recalcLast = null;

    /** Kolejka, której dotyczy pasek (0 = żadna). */
    abstract protected function recalcMatchdayId(): int;

    /** Po zakończeniu przeliczenia: odświeżenie danych komponentu. */
    abstract protected function afterRecalc(): void;

    /** @return array<string, mixed>|null */
    #[Computed]
    public function recalcProgress(): ?array
    {
        return $this->recalcMatchdayId() ? RecalcProgress::snapshot($this->recalcMatchdayId()) : null;
    }

    public function mountWatchesRecalc(): void
    {
        $this->watchRecalc();
    }

    /** Otwarcie strony albo zmiana kolejki: przeliczenie mogło ruszyć wcześniej albo na innym urządzeniu. */
    protected function watchRecalc(): void
    {
        $this->recalcLast = null;
        $this->recalcRunning = $this->recalcMatchdayId() > 0 && RecalcProgress::active($this->recalcMatchdayId());
        unset($this->recalcProgress);
    }

    /** Odpytywane co chwilę (wire:poll), dopóki przeliczenie trwa. */
    public function checkRecalc(): void
    {
        if (! $this->recalcRunning) {
            return;
        }

        unset($this->recalcProgress);
        $progress = $this->recalcProgress;

        // Brak wpisu: wygasł albo ta sama kolejka jest otwarta na drugiej karcie i tam pasek już się skończył.
        if ($progress !== null && ! in_array($progress['status'], ['done', 'failed'], true)) {
            return;
        }

        $this->recalcRunning = false;
        $this->recalcLast = $progress;
        $this->afterRecalc();

        if ($progress !== null) {
            $this->dispatch('ui-toast', variant: $progress['status'] === 'done' ? 'success' : 'danger', text: $progress['message']);
        }
    }
}
