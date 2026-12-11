{{--
    Protokół meczu Lecha w kolumnach (okno pojedynku): gole z asystami, samobóje, kartki, zmiany. Kolumna jest tylko wtedy,
    gdy ma wpisy. Czas jako zegar czasu gry (x-match-clock, opis w podpowiedzi) przy zmianach, drugiej żółtej i czerwonej kartce.
    Przy kartkach punkty za kartki (partials.card-points), suma w nagłówku kolumny.
    Zmienne: $events (MatchEvent z player i other).
--}}
@php
    $surname = fn ($p) => $p ? \App\Support\MatchSheet::surname($p->name) : '?';
    $groups = \App\Support\MatchReport::ordered($events)->groupBy('type');
    $cardPoints = \App\Support\MatchReport::cardPoints($events);
    $titles = [
        \App\Support\MatchReport::EVENT_GOAL => __('Goals'),
        \App\Support\MatchReport::EVENT_OWN_GOAL => __('Own goals'),
        \App\Support\MatchReport::EVENT_CARD => __('Cards'),
        \App\Support\MatchReport::EVENT_SUB => __('Substitutions'),
    ];
    $columns = collect($titles)->filter(fn ($title, $type) => $groups->has($type));
    $grid = match ($columns->count()) {
        1 => '',
        2 => 'sm:grid-cols-2',
        3 => 'sm:grid-cols-3',
        default => 'sm:grid-cols-2 md:grid-cols-4',
    };
    // Jedna kolumna (np. same zmiany): wpisy jako kafelki w kilku kolumnach zamiast wąskiej listy przez całą szerokość.
    $inner = $columns->count() === 1 ? 'grid gap-2 sm:grid-cols-2 lg:grid-cols-3' : 'grid gap-2';
@endphp
@if ($columns->isNotEmpty())
    <div class="{{ $grid }} grid gap-x-5 gap-y-4 text-sm">
        @foreach ($columns as $type => $title)
            <div class="min-w-0 space-y-2">
                <div class="flex items-center gap-2 text-[11px] font-bold uppercase tracking-wider text-ui-muted">
                    {{ $title }}
                    <span class="rounded-full bg-ui-raised px-1.5 text-[10px] tabular-nums">{{ $groups[$type]->count() }}</span>
                    @if ($type === \App\Support\MatchReport::EVENT_CARD)
                        <span class="ms-auto normal-case tracking-normal" title="{{ __('Card points in the match') }}">{{ __(':count pts', ['count' => $cardPoints['total']]) }}</span>
                    @endif
                </div>
                <div class="{{ $inner }}">
                @foreach ($groups[$type] as $event)
                    <div class="flex min-w-0 items-center gap-2.5 rounded-xl bg-ui-raised/50 px-3 py-2 ring-1 ring-inset ring-ui-line/60" wire:key="pc-{{ $event->id }}">
                        <span class="grid size-7 shrink-0 place-items-center rounded-lg bg-ui-surface">
                            @switch($type)
                                @case(\App\Support\MatchReport::EVENT_GOAL)
                                    <x-ball class="size-3.5" />
                                    @break
                                @case(\App\Support\MatchReport::EVENT_OWN_GOAL)
                                    <x-ball own class="size-3.5" />
                                    @break
                                @case(\App\Support\MatchReport::EVENT_CARD)
                                    @if ($event->card === 'second_yellow')
                                        <span class="relative inline-block h-3.5 w-3.5"><span class="absolute left-0 top-0 h-3.5 w-2.5 rounded-[2px] bg-yellow-400"></span><span class="absolute left-1 top-0 h-3.5 w-2.5 rounded-[2px] bg-red-500 ring-1 ring-white dark:ring-zinc-900"></span></span>
                                    @else
                                        <span class="{{ $event->card === 'red' ? 'bg-red-500' : 'bg-yellow-400' }} inline-block h-3.5 w-2.5 rounded-[2px]"></span>
                                    @endif
                                    @break
                                @default
                                    <x-ui.icon name="arrows-right-left" variant="micro" class="size-3.5 text-club" />
                            @endswitch
                        </span>
                        @if ($type === \App\Support\MatchReport::EVENT_SUB)
                            {{-- Zmiana w dwóch wierszach (wchodzi, schodzi), żeby nazwiska się nie ucinały --}}
                            <span class="min-w-0 flex-1 leading-tight">
                                @if ($event->other)
                                    <span class="block truncate font-semibold text-green-700 dark:text-green-400" title="{{ $event->other->name }}">↑ {{ $surname($event->other) }}</span>
                                @endif
                                <span class="block truncate text-red-700 dark:text-red-400" title="{{ $event->player?->name }}">↓ {{ $surname($event->player) }}</span>
                            </span>
                        @else
                        <span class="min-w-0 flex-1 truncate">
                                <span class="font-semibold" title="{{ $event->player?->name }}">{{ $surname($event->player) }}</span>
                                @if ($type === \App\Support\MatchReport::EVENT_GOAL && $event->other)
                                    <span class="text-ui-muted" title="{{ $event->other->name }}">({{ $surname($event->other) }})</span>
                                @endif
                        </span>
                        @endif
                        @include('partials.card-points', ['info' => $cardPoints['events'][$event->id] ?? null])
                        @if ($event->slot === \App\Support\MatchReport::SHOOTOUT)
                            <span class="rounded bg-ui-raised px-1 text-[10px] font-bold text-ui-muted" title="{{ __('Penalty shootout') }}">{{ __('pens') }}</span>
                        @elseif ($event->slot !== null)
                            <x-match-clock :to="$event->slot" :title="\App\Support\MatchReport::phase($event->slot, long: true)" />
                        @endif
                    </div>
                @endforeach
                </div>
            </div>
        @endforeach
    </div>
    @if ($events->whereNotNull('slot')->isNotEmpty())
        @include('partials.match-clock-legend')
    @endif
@endif
