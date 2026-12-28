{{--
    „Twoje składy w tej kolejce” (prawa część karty kolejki na stronie głównej, App\Support\MySquads): kafelek na rozgrywki
    z nagłówkiem w ich barwach i licznikiem, wiersze zawodników równej szerokości (numer, inicjał i nazwisko, wychowanek,
    płomień formy, doświadczenie w klubie gracza). Parametry: $squads, $tipUrl (wybór składu na /tips),
    $freeSlots i $matchdayId (wolne miejsca na sparing, 28.12.2026).
    28.12.2026 (MolaQ): za polami zawodników herb i nazwa rywala (SquadRivals, przygaszone), w Lidze Legend dwie strefy
    po trzy pola; sparing w nagłówku jako „Sparing”, miejsce z puli bez rywala z losowaniem i wyborem rywala od razu,
    wolne miejsce z dopisaniem do puli (pages::home.friendly-picker otwiera okno i losuje).
--}}
@php
    $fmtExp = fn ($v) => \App\Support\ClubStats::experience($v);
    $freeSlots ??= [];
    $matchdayId = (int) ($matchdayId ?? 0);
    $purple = \App\Support\CompetitionColors::style(\App\Support\Friendlies::COLORS);
@endphp
<div data-share-target class="flex flex-col gap-3 bg-ui-surface px-4 py-4 sm:px-5">
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-[11px] font-bold uppercase tracking-widest text-club">{{ __('Your squads in this matchday') }}</p>
            <p class="text-xs text-ui-muted">{{ __('Flame: player form. Last number: experience in your club.') }}</p>
        </div>
        <div class="flex shrink-0 items-center gap-2">
            <a href="{{ $tipUrl }}" wire:navigate data-share-hide class="inline-flex items-center gap-1 text-sm font-semibold text-club hover:underline">
                {{ __('Change squads') }} <x-ui.icon name="arrow-right" variant="micro" />
            </a>
            <x-share-image :title="__('Your squads in this matchday')" class="text-ui-muted" />
        </div>
    </div>

    <div class="grid gap-3 sm:grid-cols-2">
        @foreach ($squads as $squad)
            <div wire:key="squad-{{ $squad['set'] }}" class="overflow-hidden rounded-xl border border-ui-line bg-ui-raised/40">
                <div class="comp-banner flex items-center justify-between gap-2 !rounded-none !border-x-0 !border-t-0 px-3 py-2 !shadow-none" style="{{ \App\Support\CompetitionColors::style($squad['key']) }}">
                    <span class="relative truncate text-sm font-bold">{{ $squad['name'] }}</span>
                    <span class="relative shrink-0 rounded-full bg-white/20 px-2 text-[11px] font-bold tabular-nums">{{ count($squad['players']) }}/{{ $squad['max'] }}</span>
                </div>
                @if (($squad['kind'] ?? '') === 'soon')
                    {{-- Miejsce z puli bez rywala: losowanie i wybór rywala od razu, skład zostaje --}}
                    <div data-share-hide class="flex flex-col gap-2 border-b border-ui-line bg-ui-raised/60 px-3 py-2.5 text-xs">
                        <span>{{ __('The pool assigns a rival 3 hours before kick-off. Do not want to wait?') }}</span>
                        <span class="flex flex-wrap gap-2">
                            <button type="button" x-on:click="$dispatch('friendly-draw', { matchday: {{ $matchdayId }} })" class="comp-chip inline-flex items-center gap-1 rounded-full px-3 py-1.5 font-bold shadow-sm" style="{{ $purple }}">
                                <x-ui.icon name="sparkles" variant="micro" class="size-3.5" />{{ __('Draw a rival now') }}
                            </button>
                            <button type="button" x-on:click="$dispatch('friendly-pick', { matchday: {{ $matchdayId }} })" class="inline-flex items-center gap-1 rounded-full px-3 py-1.5 font-bold ring-1 ring-ui-line hover:bg-ui-raised">
                                <x-ui.icon name="list-bullet" variant="micro" class="size-3.5" />{{ __('Pick from the list') }}
                            </button>
                        </span>
                    </div>
                @endif
                @php
                    // Strefy kart: Liga Legend dwie (po połowie pól), reszta jedna na wszystkie pola.
                    $zones = $squad['rivals'] ?? [];
                    $split = count($zones) === 2 ? (int) ceil($squad['max'] / 2) : $squad['max'];
                    $ranges = count($zones) === 2 ? [[0, $split, $zones[0]], [$split, $squad['max'], $zones[1]]] : [[0, $squad['max'], $zones[0] ?? null]];
                @endphp
                @foreach ($ranges as $zi => [$from, $to, $zone])
                    <div @class(['relative overflow-hidden', 'border-t border-dashed border-ui-line' => $zi > 0])>
                        @if ($zone)
                            {{-- Rywal w tle: herb i nazwa po prawej, przygaszone, żeby nazwiska zostały czytelne --}}
                            <div aria-hidden="true" class="pointer-events-none absolute inset-y-0 right-2 flex max-w-[48%] items-center justify-end gap-2 opacity-[.16]">
                                @php $teams = $zone['teams'] ?? []; @endphp
                                @if (count($teams) === 1)
                                    <span class="line-clamp-2 text-right text-lg font-black uppercase leading-tight">{{ $teams[0]['name'] }}</span>
                                    <x-crest :team="$teams[0]['team']" :user-id="$teams[0]['user_id']" :bot="$teams[0]['bot']" :size="52" :pennant="false" class="shrink-0" />
                                @elseif (count($teams) === 2)
                                    <span class="flex flex-col items-center gap-1">
                                        <span class="flex items-center gap-1.5">
                                            <x-crest :team="$teams[0]['team']" :user-id="$teams[0]['user_id']" :bot="$teams[0]['bot']" :size="38" :pennant="false" />
                                            <span class="text-sm font-black uppercase">{{ __('or') }}</span>
                                            <x-crest :team="$teams[1]['team']" :user-id="$teams[1]['user_id']" :bot="$teams[1]['bot']" :size="38" :pennant="false" />
                                        </span>
                                        <span class="max-w-full truncate text-[11px] font-black uppercase">{{ $teams[0]['name'] }} · {{ $teams[1]['name'] }}</span>
                                    </span>
                                @elseif (count($teams) > 2)
                                    <span class="text-right text-lg font-black uppercase leading-tight">{{ $zone['label'] }}</span>
                                    <span class="grid shrink-0 grid-cols-2 gap-1">
                                        @foreach ($teams as $candidate)
                                            <x-crest :team="$candidate['team']" :user-id="$candidate['user_id']" :bot="$candidate['bot']" :size="26" :pennant="false" />
                                        @endforeach
                                    </span>
                                @else
                                    <span class="line-clamp-2 text-right text-lg font-black uppercase leading-tight">{{ $zone['label'] }}</span>
                                    <span class="grid size-12 shrink-0 place-items-center rounded-b-[45%] rounded-t-md border-2 border-dashed border-current text-2xl font-black">?</span>
                                @endif
                            </div>
                        @endif
                        {{-- Zawsze tyle wierszy, ile wolno wystawić: puste miejsca zachowują stałą wysokość bloku, pierwsze prowadzi do wyboru --}}
                        <ul class="relative divide-y divide-ui-line px-1.5 py-1">
                            @for ($slot = $from; $slot < $to; $slot++)
                                @if ($player = $squad['players'][$slot] ?? null)
                                    <li class="grid grid-cols-[1.75rem_minmax(0,1fr)_2.75rem_2.25rem] items-center gap-2 rounded-md px-1.5 py-1.5 text-sm transition-colors duration-150 hover:bg-ui-raised/70">
                                        <span class="rounded-md border border-ui-line bg-ui-surface py-0.5 text-center text-[11px] font-bold tabular-nums text-ui-muted">{{ $player['number'] ?? '–' }}</span>
                                        <span class="flex min-w-0 items-center gap-1 font-semibold">
                                            <span class="truncate">{{ $player['name'] }}</span>
                                            @if ($player['academy'])
                                                <x-ui.icon name="academic-cap" variant="micro" class="size-3.5 shrink-0 text-club" title="{{ __('Academy player') }}" />
                                            @endif
                                        </span>
                                        <span class="flex items-center justify-end gap-0.5 text-[11px] font-bold tabular-nums text-amber-600 dark:text-amber-400" title="{{ __('Form: experience from the last :count Lech matches', ['count' => \App\Support\MatchReport::FORM_MATCHES]) }}">
                                            <x-ui.icon name="fire" variant="micro" class="size-3" />{{ $fmtExp($player['form']) }}
                                        </span>
                                        <span class="text-right text-[11px] tabular-nums text-ui-muted" title="{{ __('Experience in your club') }}">{{ $fmtExp($player['experience']) }}</span>
                                    </li>
                                @else
                                    <li class="grid grid-cols-[1.75rem_minmax(0,1fr)_2.75rem_2.25rem] items-center gap-2 px-1.5 py-1.5 text-sm">
                                        <span class="rounded-md border border-dashed border-ui-line py-0.5 text-center text-[11px] font-bold text-ui-muted/60">–</span>
                                        @if ($slot === count($squad['players']))
                                            <a href="{{ $tipUrl }}" wire:navigate data-share-hide class="col-span-3 flex items-center gap-1 font-semibold text-club hover:underline">
                                                <x-ui.icon name="plus" variant="micro" /> {{ __('Pick players') }}
                                            </a>
                                        @else
                                            <span class="col-span-3 h-5 rounded border border-dashed border-ui-line/70"></span>
                                        @endif
                                    </li>
                                @endif
                            @endfor
                        </ul>
                    </div>
                @endforeach
            </div>
        @endforeach
        @foreach ($freeSlots as $set)
            {{-- Wolne miejsce na sparing (28.12.2026): dopisanie do puli albo rywal od razu (losowanie, lista) --}}
            <div wire:key="squad-free-{{ $set }}" data-share-hide class="flex flex-col gap-2 rounded-xl border-2 border-dashed border-ui-line bg-ui-raised/40 px-3 py-3 text-sm">
                <span class="flex items-center justify-between gap-2">
                    <span class="font-bold">{{ __('Free slot for a friendly') }}</span>
                    <span class="rounded-full bg-ui-surface px-2 text-[11px] font-bold uppercase tracking-wide text-ui-muted">{{ \App\Enums\CompetitionType::from($set)->label() }}</span>
                </span>
                <span class="text-xs text-ui-muted">{{ __('Play a friendly in this matchday. Only for the record, no table points.') }}</span>
                @if (! auth()->user()?->friendly_pool)
                    <button type="button" wire:click="joinFriendlyPool" wire:loading.attr="disabled" class="comp-chip ui-shimmer inline-flex w-fit items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-bold shadow-sm" style="{{ $purple }}">
                        <x-ui.icon name="sparkles" variant="micro" class="size-3.5" />{{ __('Join the friendly pool') }}
                    </button>
                @else
                    <span class="text-xs text-ui-muted">{{ __('You are in the pool: it assigns a rival when this is the next matchday.') }}</span>
                @endif
                <span class="flex flex-wrap gap-3 text-xs font-semibold text-club">
                    <button type="button" x-on:click="$dispatch('friendly-draw', { matchday: {{ $matchdayId }} })" class="hover:underline">{{ __('Draw a rival now') }}</button>
                    <button type="button" x-on:click="$dispatch('friendly-pick', { matchday: {{ $matchdayId }} })" class="hover:underline">{{ __('Pick from the list') }}</button>
                </span>
            </div>
        @endforeach
    </div>
</div>
