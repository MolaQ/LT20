{{--
    Postęp przeliczenia kolejki (App\Livewire\Concerns\WatchesRecalc, RecalcProgress::snapshot).
    $progress: stan z listą etapów, $running: czy odpytywać na żywo.
--}}
@php
    $failed = $progress['status'] === 'failed';
    $settled = in_array($progress['status'], ['settled', 'done'], true);
@endphp
<div @if ($running) wire:poll.750ms="checkRecalc" @endif class="space-y-3 rounded-xl border border-ui-line bg-ui-raised p-3" data-recalc="{{ $progress['status'] }}">
    <div class="space-y-1.5" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress['percent'] }}" aria-label="{{ __('Matchday recalculation') }}">
        <div class="flex justify-between gap-3 text-xs font-semibold">
            <span>{{ $progress['label'] }}</span>
            <span class="tabular-nums">{{ $running ? $progress['percent'].'%' : ($failed ? '' : __(':count s', ['count' => max(1, $progress['seconds'])])) }}</span>
        </div>
        <div class="h-2.5 overflow-hidden rounded-full bg-ui-line">
            <div @class(['h-full rounded-full transition-[width] duration-700', 'bg-red-600' => $failed, 'bg-green-600' => ! $failed && ! $running, 'bg-lech-600' => $running])
                style="width: {{ $progress['percent'] }}%"></div>
        </div>
    </div>

    <ul class="space-y-1 text-xs">
        @foreach ($progress['stages'] as $stage)
            <li class="flex items-center gap-2" data-stage="{{ $stage['key'] }}" data-state="{{ $stage['state'] }}">
                <span class="grid size-4 shrink-0 place-items-center" aria-hidden="true">
                    @if ($stage['state'] === 'done')
                        <x-ui.icon name="check-circle" class="size-4 text-green-600" />
                    @elseif ($stage['state'] === 'failed')
                        <x-ui.icon name="exclamation-triangle" class="size-4 text-red-600" />
                    @elseif ($stage['state'] === 'current')
                        <span class="size-3 animate-spin rounded-full border-2 border-club border-t-transparent motion-reduce:animate-none"></span>
                    @else
                        <span class="size-2 rounded-full bg-ui-line"></span>
                    @endif
                </span>
                <span @class(['font-bold' => $stage['state'] === 'current', 'text-ui-muted' => $stage['state'] === 'todo'])>{{ $stage['label'] }}</span>
                @if ($stage['state'] !== 'todo')
                    <span class="sr-only">{{ ['done' => __('Done'), 'current' => __('In progress'), 'failed' => __('Error')][$stage['state']] }}</span>
                @endif
            </li>
        @endforeach
    </ul>

    @if ($running && $settled)
        <p class="text-xs font-semibold text-green-700 dark:text-green-400">{{ __('The points are ready, players can already see them.') }}</p>
    @elseif (! $running && $progress['message'] !== '')
        <p class="text-xs">{{ $progress['message'] }}</p>
    @elseif ($progress['status'] === 'queued')
        <p class="text-xs text-ui-muted">{{ __('The recalculation starts within a minute (queue worker or cron).') }}</p>
    @endif

    @if ($running && $progress['stalled'])
        {{-- Worker albo cron nie działa: przeliczenie od razu, w tym żądaniu (RecalcProgress::runNow) --}}
        <p class="text-xs text-ui-muted">{{ __('The queue is not responding. You can recalculate right away, it may take a minute.') }}</p>
        <x-ui.btn class="w-full" size="sm" variant="primary" icon="bolt" wire:click="recalculateNow" wire:loading.attr="disabled" wire:target="recalculateNow">
            <span wire:loading.remove wire:target="recalculateNow">{{ __('Recalculate now (without the queue)') }}</span>
            <span wire:loading wire:target="recalculateNow">{{ __('Recalculating without the queue') }}…</span>
        </x-ui.btn>
    @endif
</div>
