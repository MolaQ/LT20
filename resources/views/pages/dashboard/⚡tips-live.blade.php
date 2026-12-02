<?php

use App\Models\Matchday;
use App\Support\AdminPulse;
use App\Support\HomeStats;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Pulpit panelu: typy kolejki na żywo (odświeżane co 20 s, tylko gdy karta jest widoczna).
 * Krzywa narastających typów z ostatnich 48 godzin przed gwizdkiem i puls kolejki (typy, składy, odpowiedzi).
 * Liczby z pamięci podręcznej (15 s), wspólne z pulsem strony głównej.
 */
new class extends Component {
    public int $matchdayId;

    public function render(): View
    {
        $matchday = Matchday::find($this->matchdayId);

        return $this->view([
            'matchday' => $matchday,
            'curve' => $matchday ? AdminPulse::tipsCurve($matchday) : null,
            'live' => $matchday ? HomeStats::live($matchday) : null,
        ]);
    }
}; ?>

<div wire:poll.20s.visible class="flex h-full flex-col gap-3">
    <div class="flex items-center justify-between gap-2">
        <x-ui.heading size="lg">{{ __('Live tips') }}</x-ui.heading>
        <span class="inline-flex items-center gap-1.5 rounded-full bg-green-500/10 px-2.5 py-1 text-xs font-semibold text-green-700 dark:text-green-400">
            <span class="size-2 animate-pulse rounded-full bg-green-500"></span>{{ __('Live · every 20 s') }}
        </span>
    </div>
    @if ($curve && $live)
        @php
            // Wykres: oś Y do liczby graczy (albo typów, gdy jest ich więcej), punkty co godzinę.
            $points = $curve['points'];
            $max = max(1, $live['players'], $curve['total']);
            $w = 480; $h = 150; $last = count($points) - 1;
            $xy = fn (int $i, int $v) => round($i * $w / max(1, $last), 1).','.round($h - $v * ($h - 8) / $max, 1);
            $line = collect($points)->map(fn ($v, $i) => $xy($i, $v))->implode(' ');
            $area = '0,'.$h.' '.$line.' '.$w.','.$h;
            $now = end($points);
        @endphp
        <div class="relative">
            <svg viewBox="0 0 {{ $w }} {{ $h }}" preserveAspectRatio="none" class="h-40 w-full overflow-visible" role="img"
                aria-label="{{ __('Tips placed') }}: {{ $now }} / {{ $live['players'] }}">
                @foreach ([0.25, 0.5, 0.75] as $grid)
                    <line x1="0" x2="{{ $w }}" y1="{{ $h * $grid }}" y2="{{ $h * $grid }}" class="stroke-ui-line" stroke-dasharray="3 4" vector-effect="non-scaling-stroke" />
                @endforeach
                <polygon points="{{ $area }}" class="fill-club/10" />
                <polyline points="{{ $line }}" fill="none" class="stroke-club" stroke-width="2.5" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
            </svg>
            <span class="absolute end-0 top-0 rounded-md bg-club px-1.5 py-0.5 text-[11px] font-bold text-club-ink tabular-nums">{{ __('now: :count', ['count' => $now]) }}</span>
            <span class="absolute start-0 top-0 text-[11px] text-ui-muted tabular-nums">{{ $max }}</span>
        </div>
        <div class="flex justify-between text-[11px] text-ui-muted">
            <span>{{ __('48 h before') }}</span>
            <span>{{ $curve['to']->lt(now()) ? __('kick-off') : __('now') }}</span>
        </div>
        <ul class="mt-auto space-y-1.5 text-sm">
            <li class="flex items-center gap-2"><span class="size-2 rounded-full bg-club"></span>{{ __(':tips / :players tipping (:percent%)', ['tips' => $live['tips'], 'players' => $live['players'], 'percent' => $live['percent']]) }}</li>
            <li class="flex items-center gap-2"><span class="size-2 rounded-full bg-amber-500"></span>{{ __(':set / :total squads set', ['set' => $live['squads'], 'total' => $live['squads_total']]) }}</li>
            <li class="flex items-center gap-2"><span class="size-2 rounded-full bg-green-500"></span>{{ trans_choice(':count answer to questions|:count answers to questions', $live['answers'], ['count' => $live['answers']]) }}</li>
        </ul>
    @else
        <x-ui.text>{{ __('No matchday in progress.') }}</x-ui.text>
    @endif
</div>
