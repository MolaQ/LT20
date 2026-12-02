<?php

use App\Support\HomeStats;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Liczby serwisu na dole strony głównej (gracze, oddane typy, rozegrane pojedynki, zdobyte trofea).
 * Wydzielone z welcome (02.12.2026): wire:poll odświeża tylko ten kafelek, a nie całą stronę główną.
 * Nowa wartość dochodzi płynnie (uiTween).
 */
new class extends Component {
    /** @return array<int, array{icon: string, value: int, label: string}> */
    #[Computed]
    public function numbers(): array
    {
        return HomeStats::numbers();
    }
}; ?>

<section wire:poll.60s.visible class="grid grid-cols-2 gap-4 lg:grid-cols-4">
    @foreach ($this->numbers as $number)
        <div wire:key="number-{{ $loop->index }}" x-data="uiTween" data-to="{{ $number['value'] }}" :class="bump && 'ring-2 ring-club/50'"
            class="flex items-center gap-3 rounded-2xl border border-ui-line bg-ui-surface p-4 transition">
            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-ui-raised">
                <x-ui.icon :name="$number['icon']" class="size-5 text-club" />
            </span>
            <div class="min-w-0">
                <div class="font-display text-xl font-bold leading-none tabular-nums text-ui-ink" x-text="shown">{{ number_format($number['value'], 0, ',', ' ') }}</div>
                <div class="text-[11px] font-semibold uppercase leading-tight tracking-wide text-ui-muted">{{ $number['label'] }}</div>
            </div>
        </div>
    @endforeach
</section>
