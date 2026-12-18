{{--
    Asystent typowania (18.12.2026, tryby automatu dla graczy): ustawienia z ikonami i jeden przycisk „Uzupełnij wszystko”,
    który zajmuje wolne miejsca w składach i odpowiada na pytania według ustawień (Support\PlayerAssist::fillAll).
    Wybrani zawodnicy i udzielone odpowiedzi zostają, poprawki gracz robi ręcznie. Parametr: $prefs (PlayerAssist::prefs).
--}}
@php
    $strategyOptions = [
        'experience' => ['icon' => 'star', 'tone' => 'text-amber-500', 'label' => __('Most experienced'), 'hint' => __('The star under a player: experience in your club.')],
        'form' => ['icon' => 'fire', 'tone' => 'text-orange-500', 'label' => __('Best form'), 'hint' => __('The flame under a player: form from the last Lech matches.')],
        'least' => ['icon' => 'academic-cap', 'tone' => 'text-sky-500', 'label' => __('Least experienced'), 'hint' => __('A chance for those who play less often.')],
        'random' => ['icon' => 'arrows-right-left', 'tone' => 'text-violet-500', 'label' => __('Random'), 'hint' => __('A draw from the available players.')],
    ];
    $tiredOptions = [
        'never' => ['icon' => 'no-symbol', 'tone' => 'text-rose-500', 'label' => __('Never'), 'hint' => __('Tired players are always skipped.')],
        'bots' => ['icon' => 'cpu-chip', 'tone' => 'text-sky-500', 'label' => __('Only against bots'), 'hint' => __('Tired players only where your rival is a bot.')],
        'last' => ['icon' => 'arrow-uturn-left', 'tone' => 'text-amber-500', 'label' => __('When others are missing'), 'hint' => __('First the rested players, the tired ones fill the gaps.')],
        'always' => ['icon' => 'check-circle', 'tone' => 'text-emerald-500', 'label' => __('Like everybody else'), 'hint' => __('The strategy decides, tiredness does not matter.')],
    ];
    $dropdowns = [
        'strategy' => ['title' => __('Line-up strategy'), 'options' => $strategyOptions],
        'tired' => ['title' => __('Tired players'), 'options' => $tiredOptions],
    ];
@endphp

<div x-data="{ prefs: @js($prefs), open: false, menu: null }" class="rounded-2xl border border-club/25 bg-gradient-to-br from-club/[0.07] to-transparent">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2 p-3">
        <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-club text-club-ink shadow-sm"><x-ui.icon name="sparkles" variant="mini" class="size-5" /></span>
        <div class="min-w-0 flex-1">
            <div class="text-sm font-bold">{{ __('Tipping assistant') }}</div>
            <div class="text-[11px] leading-snug text-ui-muted">{{ __('One click fills the free places in all line-ups and the questions. Your choices stay, corrections by hand.') }}</div>
        </div>
        <button type="button" x-on:click="$wire.assistFill(prefs)" wire:loading.attr="disabled" wire:target="assistFill"
            class="inline-flex h-10 w-full items-center justify-center gap-1.5 rounded-xl bg-club px-4 text-sm font-bold text-club-ink shadow-sm transition active:scale-95 disabled:opacity-60 sm:w-auto">
            <x-ui.icon name="sparkles" variant="micro" class="size-4" wire:loading.remove wire:target="assistFill" />
            <x-ui.icon name="arrow-path" variant="micro" class="size-4 animate-spin" wire:loading wire:target="assistFill" />
            {{ __('Fill in everything') }}
        </button>
    </div>

    {{-- Podsumowanie ustawień: ikony wybranych opcji; klik rozwija ustawienia --}}
    <button type="button" x-on:click="open = !open" :aria-expanded="open"
        class="flex w-full flex-wrap items-center gap-1.5 border-t border-ui-line/70 px-3 py-2 text-left text-[11px] font-semibold transition last:rounded-b-2xl hover:bg-ui-raised/50">
        @foreach ($strategyOptions as $value => $option)
            <span x-show="prefs.strategy === @js($value)" class="inline-flex items-center gap-1 rounded-full bg-ui-surface px-2 py-0.5 shadow-sm"><x-ui.icon :name="$option['icon']" variant="micro" class="size-3.5 {{ $option['tone'] }}" />{{ $option['label'] }}</span>
        @endforeach
        @foreach ($tiredOptions as $value => $option)
            <span x-show="prefs.tired === @js($value)" class="inline-flex items-center gap-1 rounded-full bg-ui-surface px-2 py-0.5 shadow-sm"><x-plaster class="size-3.5" />{{ $option['label'] }}</span>
        @endforeach
        <span x-show="prefs.like_before" class="inline-flex items-center gap-1 rounded-full bg-ui-surface px-2 py-0.5 shadow-sm"><x-ui.icon name="arrow-path" variant="micro" class="size-3.5 text-club" />{{ __('Answer like before') }}</span>
        <span x-show="prefs.sides === 'random'" class="inline-flex items-center gap-1 rounded-full bg-ui-surface px-2 py-0.5 shadow-sm"><x-ui.icon name="swords" class="size-3.5 text-orange-500" /><x-ui.icon name="shield" class="size-3.5 text-sky-500" />{{ __('Random sides') }}</span>
        <span class="ms-auto inline-flex items-center gap-1 text-club">{{ __('Settings') }}<x-ui.icon name="chevron-down" variant="micro" class="size-3.5 transition" ::class="open && 'rotate-180'" /></span>
    </button>

    <div x-show="open" x-transition.opacity x-cloak class="border-t border-ui-line/70">
        <div class="grid gap-3 p-3 sm:grid-cols-2">
            {{-- Rozwijane listy z ikoną i krótkim wyjaśnieniem każdej opcji --}}
            @foreach ($dropdowns as $key => $dropdown)
                <div class="relative" x-on:click.outside="menu === @js($key) && (menu = null)">
                    <div class="mb-1 flex items-center gap-1 text-[11px] font-semibold uppercase tracking-wide text-ui-muted">
                        @if ($key === 'tired')<x-plaster class="size-3.5" />@else<x-ui.icon name="user-group" variant="micro" class="size-3.5" />@endif
                        {{ $dropdown['title'] }}
                    </div>
                    <button type="button" x-on:click="menu = menu === @js($key) ? null : @js($key)" :aria-expanded="menu === @js($key)"
                        class="flex w-full items-center gap-2 rounded-xl border border-ui-line bg-ui-surface px-3 py-2 text-left text-sm font-semibold shadow-sm">
                        @foreach ($dropdown['options'] as $value => $option)
                            <span x-show="prefs.{{ $key }} === @js($value)" class="flex min-w-0 flex-1 items-center gap-2"><x-ui.icon :name="$option['icon']" variant="mini" class="size-5 {{ $option['tone'] }}" /><span class="truncate">{{ $option['label'] }}</span></span>
                        @endforeach
                        <x-ui.icon name="chevron-down" variant="micro" class="size-4 text-ui-muted" />
                    </button>
                    <div x-show="menu === @js($key)" x-transition.opacity.duration.100ms x-cloak role="listbox"
                        class="absolute inset-x-0 top-full z-30 mt-1 overflow-hidden rounded-xl border border-ui-line bg-ui-surface p-1 shadow-xl">
                        @foreach ($dropdown['options'] as $value => $option)
                            <button type="button" role="option" :aria-selected="prefs.{{ $key }} === @js($value)" x-on:click="prefs.{{ $key }} = @js($value); menu = null"
                                class="flex w-full items-start gap-2.5 rounded-lg px-2.5 py-2 text-left transition hover:bg-ui-raised"
                                :class="prefs.{{ $key }} === @js($value) && 'bg-club/10'">
                                <x-ui.icon :name="$option['icon']" variant="mini" class="mt-0.5 size-5 {{ $option['tone'] }}" />
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">{{ $option['label'] }}</span>
                                    <span class="block text-[11px] leading-snug text-ui-muted">{{ $option['hint'] }}</span>
                                </span>
                                <x-ui.icon name="check" variant="micro" class="mt-1 size-4 text-club" x-show="prefs.{{ $key }} === '{{ $value }}'" />
                            </button>
                        @endforeach
                    </div>
                </div>
            @endforeach

            {{-- Pytania: jak poprzednio i podział stron --}}
            <label class="flex cursor-pointer items-start gap-2.5 rounded-xl border border-ui-line bg-ui-surface p-2.5 shadow-sm">
                <x-ui.icon name="arrow-path" variant="mini" class="mt-0.5 size-5 text-club" />
                <span class="min-w-0 flex-1">
                    <span class="block text-sm font-semibold">{{ __('Answer like before') }}</span>
                    <span class="block text-[11px] leading-snug text-ui-muted">{{ __('Empty questions you have answered in an earlier matchday get the same answer and side.') }}</span>
                </span>
                <span class="relative mt-0.5 inline-flex shrink-0">
                    <input type="checkbox" x-model="prefs.like_before" class="peer sr-only">
                    <span class="h-6 w-11 rounded-full bg-ui-line transition peer-checked:bg-club"></span>
                    <span class="absolute start-0.5 top-0.5 size-5 rounded-full bg-white shadow transition peer-checked:translate-x-5"></span>
                </span>
            </label>

            <div class="rounded-xl border border-ui-line bg-ui-surface p-2.5 shadow-sm">
                <div class="flex items-start gap-2.5">
                    <span class="mt-0.5 flex shrink-0"><x-ui.icon name="swords" class="size-5 text-orange-500" /><x-ui.icon name="shield" class="-ms-1 size-5 text-sky-500" /></span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm font-semibold">{{ __('Attack and defence') }}</span>
                        <span class="block text-[11px] leading-snug text-ui-muted" x-text="prefs.sides === 'random' ? @js(__('Half of your answered questions go to attack and the rest to defence, at random.')) : @js(__('You choose the sides yourself (or they stay like before).'))"></span>
                    </span>
                </div>
                <div class="mt-2 flex gap-1 rounded-xl bg-ui-raised p-1" role="radiogroup">
                    <button type="button" role="radio" :aria-checked="prefs.sides === 'keep'" x-on:click="prefs.sides = 'keep'" class="flex flex-1 items-center justify-center gap-1 rounded-lg py-1.5 text-xs font-bold transition" :class="prefs.sides === 'keep' ? 'bg-ui-surface shadow' : 'text-ui-muted'"><x-ui.icon name="hand-raised" variant="micro" class="size-3.5" />{{ __('I decide') }}</button>
                    <button type="button" role="radio" :aria-checked="prefs.sides === 'random'" x-on:click="prefs.sides = 'random'" class="flex flex-1 items-center justify-center gap-1 rounded-lg py-1.5 text-xs font-bold transition" :class="prefs.sides === 'random' ? 'bg-ui-surface shadow' : 'text-ui-muted'"><x-ui.icon name="arrows-right-left" variant="micro" class="size-3.5" />{{ __('Draw') }}</button>
                </div>
            </div>
        </div>
        <p class="px-3 pb-3 text-[11px] text-ui-muted">{{ __('Settings are saved when you press the button. Resting players are never picked.') }}</p>
    </div>
</div>
