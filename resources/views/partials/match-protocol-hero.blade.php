{{--
    Zwarty protokół meczu Lecha (18.12.2026): strona główna, baner kolejki ($dark, tło klubu) i sekcja „Ostatnia kolejka”.
    Dwie sekcje w tej samej siatce kafelków (bramki i kartki, zmiany), w każdym kafelku stałe kolumny: zegar czasu gry
    (x-match-clock, opis etapu w podpowiedzi), ikona, nazwiska, punkty za kartkę, więc wszystko jest wyrównane.
    Zmienne: $events (MatchEvent z player i other), $dark (domyślnie true).
--}}
@php
    $surname = fn ($p) => $p ? \App\Support\MatchSheet::surname($p->name) : '?';
    $ordered = \App\Support\MatchReport::ordered($events);
    $cardPoints = \App\Support\MatchReport::cardPoints($events);
    $dark = $dark ?? true;
    $c = $dark
        ? ['box' => 'relative mx-auto w-full max-w-3xl rounded-2xl bg-white/10 p-3 text-white ring-1 ring-white/15 backdrop-blur-sm sm:p-4', 'tile' => 'bg-black/15', 'muted' => 'text-white/60', 'soft' => 'text-white/70', 'in' => 'text-green-300', 'out' => 'text-red-300', 'line' => 'border-white/10', 'clock' => 'rounded-full bg-white p-0.5']
        : ['box' => 'w-full', 'tile' => 'bg-ui-raised/60 ring-1 ring-inset ring-ui-line/60', 'muted' => 'text-ui-muted', 'soft' => 'text-ui-muted', 'in' => 'text-green-700 dark:text-green-400', 'out' => 'text-red-700 dark:text-red-400', 'line' => 'border-ui-line', 'clock' => ''];
    $sections = array_filter([
        [__('Goals and cards'), 'bolt', $ordered->where('type', '!=', \App\Support\MatchReport::EVENT_SUB)],
        [__('Substitutions'), 'arrows-right-left', $ordered->where('type', \App\Support\MatchReport::EVENT_SUB)],
    ], fn ($s) => $s[2]->isNotEmpty());
@endphp
<div class="{{ $c['box'] }} space-y-3">
    @foreach ($sections as [$title, $icon, $list])
        <div @class(['space-y-2', 'border-t pt-3 '.$c['line'] => ! $loop->first])>
            <div class="flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider {{ $c['muted'] }}">
                <x-ui.icon :name="$icon" variant="micro" class="size-3.5" />{{ $title }}
            </div>
            <div class="grid gap-1.5 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($list as $event)
                    <div class="flex h-10 min-w-0 items-center gap-2 rounded-xl px-2.5 text-sm {{ $c['tile'] }}" wire:key="ph-{{ $event->id }}">
                        {{-- Zegar zawsze w tej samej kolumnie (pusty, gdy wpis nie ma czasu) --}}
                        <span class="flex w-5 shrink-0 justify-center">
                            @if ($event->slot === \App\Support\MatchReport::SHOOTOUT)
                                <span class="text-[10px] font-bold {{ $c['muted'] }}" title="{{ __('Penalty shootout') }}">{{ __('pens') }}</span>
                            @elseif ($event->slot !== null)
                                <span class="{{ $c['clock'] }} inline-flex"><x-match-clock :to="$event->slot" :title="\App\Support\MatchReport::phase($event->slot, long: true)" /></span>
                            @endif
                        </span>
                        <span class="flex w-4 shrink-0 justify-center">
                            @switch($event->type)
                                @case(\App\Support\MatchReport::EVENT_GOAL)
                                    <x-ball class="size-4" />
                                    @break
                                @case(\App\Support\MatchReport::EVENT_OWN_GOAL)
                                    <x-ball own class="size-4" />
                                    @break
                                @case(\App\Support\MatchReport::EVENT_CARD)
                                    @if ($event->card === 'second_yellow')
                                        <span class="relative inline-block h-3.5 w-3.5"><span class="absolute left-0 top-0 h-3.5 w-2.5 rounded-[2px] bg-yellow-400"></span><span class="absolute left-1 top-0 h-3.5 w-2.5 rounded-[2px] bg-red-500 ring-1 ring-white"></span></span>
                                    @else
                                        <span class="{{ $event->card === 'red' ? 'bg-red-500' : 'bg-yellow-400' }} inline-block h-3.5 w-2.5 rounded-[2px]"></span>
                                    @endif
                                    @break
                                @default
                                    <x-ui.icon name="arrows-right-left" variant="micro" class="size-3.5 {{ $c['muted'] }}" />
                            @endswitch
                        </span>
                        <span class="min-w-0 flex-1 truncate">
                            @if ($event->type === \App\Support\MatchReport::EVENT_SUB)
                                @if ($event->other)
                                    <span class="font-semibold {{ $c['in'] }}" title="{{ $event->other->name }}">↑ {{ $surname($event->other) }}</span>
                                @endif
                                <span class="{{ $c['out'] }}" title="{{ $event->player?->name }}">↓ {{ $surname($event->player) }}</span>
                            @else
                                <span class="font-semibold" title="{{ $event->player?->name }}">{{ $surname($event->player) }}</span>
                                @if ($event->type === \App\Support\MatchReport::EVENT_GOAL && $event->other)
                                    <span class="{{ $c['soft'] }}" title="{{ __('Assist') }}: {{ $event->other->name }}">({{ $surname($event->other) }})</span>
                                @elseif ($event->type === \App\Support\MatchReport::EVENT_OWN_GOAL)
                                    <span class="{{ $c['soft'] }}">({{ __('own goal') }})</span>
                                @endif
                            @endif
                        </span>
                        @if ($info = $cardPoints['events'][$event->id] ?? null)
                            <span @class(['shrink-0 rounded-full px-1.5 text-[11px] font-extrabold tabular-nums', 'bg-zinc-400/30 opacity-60 line-through' => $info['void'], 'bg-yellow-300 text-yellow-950' => ! $info['void'] && $info['points'] === \App\Support\AwardRace::YELLOW_POINTS, 'bg-red-400 text-red-950' => ! $info['void'] && $info['points'] !== \App\Support\AwardRace::YELLOW_POINTS])
                                title="{{ $info['void'] ? __('Included in the two yellow cards') : __('Card points') }}">{{ __(':count pts', ['count' => $info['points']]) }}</span>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endforeach
</div>
