{{--
    Protokół meczu Lecha w banerze strony głównej (18.12.2026): zwarty, na ciemnym tle klubu.
    Najważniejsze zdarzenia (gole, samobóje, kartki) jako plakietki w jednym rzędzie, zmiany jako siatka małych kafelków.
    Zamiast legendy zegara: krótki opis etapu meczu przy wpisie (MatchReport::phase), pełny opis w podpowiedzi.
    Także w sekcji „Ostatnia kolejka” na jasnej karcie ($dark = false), zamiast kolumn z dużą legendą zegara.
    Zmienne: $events (MatchEvent z player i other), $dark (domyślnie true: baner w barwach klubu).
--}}
@php
    $surname = fn ($p) => $p ? \App\Support\MatchSheet::surname($p->name) : '?';
    $ordered = \App\Support\MatchReport::ordered($events);
    $cardPoints = \App\Support\MatchReport::cardPoints($events);
    $subs = $ordered->where('type', \App\Support\MatchReport::EVENT_SUB);
    $key = $ordered->where('type', '!=', \App\Support\MatchReport::EVENT_SUB);
    $when = fn ($event) => $event->slot === null ? null : \App\Support\MatchReport::phase($event->slot);
    $dark = $dark ?? true;
    $c = $dark
        ? ['box' => 'relative mx-auto w-full max-w-3xl rounded-2xl bg-white/10 p-3 text-white ring-1 ring-white/15 backdrop-blur-sm sm:p-4', 'pill' => 'bg-white/10 ring-white/15', 'dot' => 'bg-white', 'muted' => 'text-white/60', 'soft' => 'text-white/70', 'tile' => 'bg-black/15', 'in' => 'text-green-300', 'out' => 'text-red-300', 'line' => 'border-white/10']
        : ['box' => 'w-full', 'pill' => 'bg-ui-raised/60 ring-ui-line', 'dot' => 'bg-ui-surface ring-1 ring-ui-line', 'muted' => 'text-ui-muted', 'soft' => 'text-ui-muted', 'tile' => 'bg-ui-raised/60', 'in' => 'text-green-700 dark:text-green-400', 'out' => 'text-red-700 dark:text-red-400', 'line' => 'border-ui-line'];
    $whenLong = fn ($event) => $event->slot === null ? null : \App\Support\MatchReport::phase($event->slot, long: true);
@endphp
<div class="{{ $c['box'] }} space-y-3">
    @if ($key->isNotEmpty())
        <div class="flex flex-wrap items-center justify-center gap-2">
            @foreach ($key as $event)
                <span class="inline-flex max-w-full items-center gap-2 rounded-full py-1 pe-3 ps-1.5 text-sm ring-1 {{ $c['pill'] }}" wire:key="ph-{{ $event->id }}">
                    <span class="grid size-6 shrink-0 place-items-center rounded-full {{ $c['dot'] }}">
                        @switch($event->type)
                            @case(\App\Support\MatchReport::EVENT_GOAL)
                                <x-ball class="size-4" />
                                @break
                            @case(\App\Support\MatchReport::EVENT_OWN_GOAL)
                                <x-ball own class="size-4" />
                                @break
                            @default
                                @if ($event->card === 'second_yellow')
                                    <span class="relative inline-block h-3.5 w-3.5"><span class="absolute left-0 top-0 h-3.5 w-2.5 rounded-[2px] bg-yellow-400"></span><span class="absolute left-1 top-0 h-3.5 w-2.5 rounded-[2px] bg-red-500 ring-1 ring-white"></span></span>
                                @else
                                    <span class="{{ $event->card === 'red' ? 'bg-red-500' : 'bg-yellow-400' }} inline-block h-3.5 w-2.5 rounded-[2px]"></span>
                                @endif
                        @endswitch
                    </span>
                    <span class="min-w-0 truncate">
                        <span class="font-bold" title="{{ $event->player?->name }}">{{ $surname($event->player) }}</span>
                        @if ($event->type === \App\Support\MatchReport::EVENT_GOAL && $event->other)
                            <span class="{{ $c['soft'] }}" title="{{ __('Assist') }}: {{ $event->other->name }}">({{ $surname($event->other) }})</span>
                        @elseif ($event->type === \App\Support\MatchReport::EVENT_OWN_GOAL)
                            <span class="{{ $c['soft'] }}">({{ __('own goal') }})</span>
                        @endif
                    </span>
                    @if ($when($event))
                        <span class="shrink-0 text-[11px] {{ $c['muted'] }}" title="{{ $whenLong($event) }}">{{ $when($event) }}</span>
                    @endif
                    @if ($info = $cardPoints['events'][$event->id] ?? null)
                        <span @class(['shrink-0 rounded-full px-1.5 text-[11px] font-extrabold tabular-nums', 'bg-zinc-400/30 opacity-60 line-through' => $info['void'], 'bg-yellow-300 text-yellow-950' => ! $info['void'] && $info['points'] === \App\Support\AwardRace::YELLOW_POINTS, 'bg-red-400 text-red-950' => ! $info['void'] && $info['points'] !== \App\Support\AwardRace::YELLOW_POINTS])
                            title="{{ $info['void'] ? __('Included in the two yellow cards') : __('Card points') }}">{{ __(':count pts', ['count' => $info['points']]) }}</span>
                    @endif
                </span>
            @endforeach
        </div>
    @endif

    @if ($subs->isNotEmpty())
        <div @class(['space-y-2', 'border-t pt-3 '.$c['line'] => $key->isNotEmpty()])>
            <div class="flex items-center justify-center gap-2 text-[11px] font-bold uppercase tracking-wider {{ $c['muted'] }}">
                <x-ui.icon name="arrows-right-left" variant="micro" class="size-3.5" />{{ __('Substitutions') }}
            </div>
            <div class="grid gap-1.5 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($subs as $event)
                    <div class="flex min-w-0 items-center gap-2 rounded-xl px-2.5 py-1.5 text-sm {{ $c['tile'] }}" wire:key="ph-{{ $event->id }}">
                        <span class="min-w-0 flex-1 truncate">
                            @if ($event->other)
                                <span class="font-semibold {{ $c['in'] }}" title="{{ $event->other->name }}">↑ {{ $surname($event->other) }}</span>
                            @endif
                            <span class="{{ $c['out'] }}" title="{{ $event->player?->name }}">↓ {{ $surname($event->player) }}</span>
                        </span>
                        @if ($when($event))
                            <span class="shrink-0 text-[11px] {{ $c['muted'] }}" title="{{ $whenLong($event) }}">{{ $when($event) }}</span>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</div>
