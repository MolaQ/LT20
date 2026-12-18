{{--
    Asystent typowania (18.12.2026, tryby automatu dla graczy): domyślnie zwinięty (nagłówek, przycisk i podsumowanie).
    Ustawienia w jednej siatce wierszy (ikona, nazwa, wybór): strategia globalna, strategia dla każdego typu rozgrywek,
    zmęczeni (bateria), pytania jak poprzednio, strony pytań. Jeden przycisk „Uzupełnij wszystko” (Support\PlayerAssist::fillAll).
    Parametry: $prefs (PlayerAssist::prefs), $sets (wartość => CompetitionType), $setNames, $colors.
--}}
@php
    $strategyOptions = [
        'experience' => ['icon' => 'star', 'tone' => 'text-amber-500', 'label' => __('Most experienced'), 'hint' => __('Star: experience in your club.')],
        'form' => ['icon' => 'fire', 'tone' => 'text-orange-500', 'label' => __('Best form'), 'hint' => __('Flame: experience in your club from the last :count matchdays.', ['count' => \App\Support\Squad::CLUB_FORM_MATCHDAYS])],
        'least' => ['icon' => 'arrow-trending-up', 'tone' => 'text-sky-500', 'label' => __('Least experienced'), 'hint' => __('A chance for those who play less often in your club.')],
        'random' => ['icon' => 'arrows-right-left', 'tone' => 'text-violet-500', 'label' => __('Random'), 'hint' => __('A draw from the available players.')],
    ];
    $setOptions = ['global' => ['icon' => 'globe-europe-africa', 'tone' => 'text-ui-muted', 'label' => __('Like the global one'), 'hint' => __('Uses the global strategy above.')]] + $strategyOptions;
    $tiredOptions = [
        'never' => ['battery' => [0, 'empty'], 'label' => __('Never'), 'hint' => __('Tired players are always skipped.')],
        'bots' => ['icon' => 'cpu-chip', 'tone' => 'text-sky-500', 'label' => __('Only against bots'), 'hint' => __('Tired players only where your rival is a bot.')],
        'last' => ['battery' => [60, 'tired'], 'label' => __('When others are missing'), 'hint' => __('First the rested players, the tired ones fill the gaps.')],
        'always' => ['battery' => [100, 'full'], 'label' => __('Like everybody else'), 'hint' => __('The strategy decides, tiredness does not matter.')],
    ];
    $alpinePrefs = $prefs;
    $alpinePrefs['sets'] = [];
    foreach ($sets as $setValue => $set) {
        $alpinePrefs['sets'][$setValue] = $prefs['sets'][$setValue] ?? 'global';
    }
    $row = 'grid grid-cols-[1.75rem_minmax(0,1fr)_minmax(0,9.5rem)] sm:grid-cols-[1.75rem_minmax(0,1fr)_minmax(0,11rem)] items-center gap-2.5 rounded-xl border border-ui-line bg-ui-surface px-2.5 py-2 shadow-sm';
    $chip = 'inline-flex h-6 items-center gap-1 rounded-full bg-ui-surface px-2 shadow-sm ring-1 ring-ui-line/60';
@endphp

<div x-data="{ prefs: @js($alpinePrefs), open: false, menu: null }" class="rounded-2xl border border-club/25 bg-gradient-to-br from-club/[0.07] to-transparent">
    {{-- Nagłówek: ikona, nazwa i opis w jednej kolumnie, przycisk po prawej (na telefonie pod spodem na całą szerokość) --}}
    <div class="grid grid-cols-[2.25rem_minmax(0,1fr)] items-center gap-x-3 gap-y-2.5 p-3 sm:grid-cols-[2.25rem_minmax(0,1fr)_auto]">
        <span class="grid size-9 place-items-center rounded-xl bg-club text-club-ink shadow-sm"><x-ui.icon name="sparkles" variant="mini" class="size-5" /></span>
        <div class="min-w-0">
            <div class="text-sm font-bold leading-tight">{{ __('Tipping assistant') }}</div>
            <div class="text-[11px] leading-snug text-ui-muted">{{ __('One click: free places in the line-ups and empty questions. Your choices stay.') }}</div>
        </div>
        <button type="button" x-on:click="$wire.assistFill(prefs)" wire:loading.attr="disabled" wire:target="assistFill"
            class="col-span-2 inline-flex h-10 items-center justify-center gap-1.5 rounded-xl bg-club px-4 text-sm font-bold text-club-ink shadow-sm transition active:scale-95 disabled:opacity-60 sm:col-span-1">
            <x-ui.icon name="sparkles" variant="micro" class="size-4" wire:loading.remove wire:target="assistFill" />
            <x-ui.icon name="arrow-path" variant="micro" class="size-4 animate-spin" wire:loading wire:target="assistFill" />
            {{ __('Fill in everything') }}
        </button>
    </div>

    {{-- Podsumowanie ustawień (zwinięte): te same ikony co w ustawieniach; klik rozwija --}}
    <button type="button" x-on:click="open = !open; menu = null" :aria-expanded="open"
        class="flex w-full items-center gap-2 border-t border-ui-line/70 px-3 py-2 text-left text-[11px] font-semibold transition hover:bg-ui-raised/50" :class="!open && 'rounded-b-2xl'">
        <span class="flex min-w-0 flex-1 flex-wrap items-center gap-1.5">
            @foreach ($strategyOptions as $value => $option)
                <span x-show="prefs.strategy === '{{ $value }}'" class="{{ $chip }}"><x-ui.icon :name="$option['icon']" variant="micro" class="size-3.5 {{ $option['tone'] }}" />{{ $option['label'] }}</span>
            @endforeach
            <span x-show="Object.values(prefs.sets).some(v => v !== 'global')" class="{{ $chip }}"><x-ui.icon name="squares-2x2" variant="micro" class="size-3.5 text-club" />{{ __('Own per competition') }}</span>
            @foreach ($tiredOptions as $value => $option)
                <span x-show="prefs.tired === '{{ $value }}'" class="{{ $chip }}"><x-battery :level="60" tone="tired" class="!h-2.5 !w-[18px]" />{{ $option['label'] }}</span>
            @endforeach
            <span x-show="prefs.like_before" class="{{ $chip }}"><x-ui.icon name="arrow-path" variant="micro" class="size-3.5 text-club" />{{ __('Answer like before') }}</span>
            <span x-show="prefs.sides === 'random'" class="{{ $chip }}"><x-ui.icon name="swords" class="size-3.5 text-orange-500" /><x-ui.icon name="shield" class="-ms-1 size-3.5 text-sky-500" />{{ __('Random sides') }}</span>
        </span>
        <span class="inline-flex shrink-0 items-center gap-1 text-club">{{ __('Settings') }}<x-ui.icon name="chevron-down" variant="micro" class="size-3.5 transition" ::class="open && 'rotate-180'" /></span>
    </button>

    <div x-show="open" x-cloak class="space-y-3 border-t border-ui-line/70 p-3">
        {{-- Skład: strategia globalna i osobna dla typów rozgrywek --}}
        <div class="space-y-1.5">
            <div class="flex items-center gap-1.5 px-0.5 text-[11px] font-bold uppercase tracking-wide text-ui-muted"><x-ui.icon name="user-group" variant="micro" class="size-3.5" />{{ __('Line-ups') }}</div>
            <div class="{{ $row }}">
                <span class="grid place-items-center"><x-ui.icon name="globe-europe-africa" variant="mini" class="size-5 text-club" /></span>
                <span class="min-w-0">
                    <span class="block text-[13px] font-semibold leading-tight">{{ __('Global strategy') }}</span>
                    <span class="block text-[11px] leading-snug text-ui-muted">{{ __('For every competition without its own choice.') }}</span>
                </span>
                @include('partials.assist-dropdown', ['model' => 'prefs.strategy', 'menuKey' => 'strategy', 'options' => $strategyOptions])
            </div>
            @foreach ($sets as $setValue => $set)
                <div class="{{ $row }}" wire:key="assist-set-{{ $setValue }}">
                    <span class="comp-chip grid size-6 place-items-center justify-self-center rounded-md" style="{{ \App\Support\CompetitionColors::style($colors[$setValue] ?? 'league_1') }}"><x-ui.icon name="trophy" variant="micro" class="size-3.5" /></span>
                    <span class="min-w-0 truncate text-[13px] font-semibold">{{ $setNames[$setValue] ?? $set->scoreSetLabel() }}</span>
                    @include('partials.assist-dropdown', ['model' => "prefs.sets['".$setValue."']", 'menuKey' => 'set-'.$setValue, 'options' => $setOptions, 'compact' => true])
                </div>
            @endforeach
        </div>

        {{-- Kondycja: zmęczeni (żółta bateria w chwili gwizdka) --}}
        <div class="space-y-1.5">
            <div class="flex items-center gap-1.5 px-0.5 text-[11px] font-bold uppercase tracking-wide text-ui-muted"><x-battery :level="60" tone="tired" class="!h-2.5 !w-[18px]" />{{ __('Fitness') }}</div>
            <div class="{{ $row }}">
                <span class="grid place-items-center"><x-battery :level="60" tone="tired" /></span>
                <span class="min-w-0">
                    <span class="block text-[13px] font-semibold leading-tight">{{ __('Tired players') }}</span>
                    <span class="block text-[11px] leading-snug text-ui-muted">{{ __('Counted at the kickoff. Resting players are never picked.') }}</span>
                </span>
                @include('partials.assist-dropdown', ['model' => 'prefs.tired', 'menuKey' => 'tired', 'options' => $tiredOptions])
            </div>
        </div>

        {{-- Pytania --}}
        <div class="space-y-1.5">
            <div class="flex items-center gap-1.5 px-0.5 text-[11px] font-bold uppercase tracking-wide text-ui-muted"><x-ui.icon name="question-mark-circle" variant="micro" class="size-3.5" />{{ __('Questions') }}</div>
            <label class="{{ $row }} cursor-pointer">
                <span class="grid place-items-center"><x-ui.icon name="arrow-path" variant="mini" class="size-5 text-club" /></span>
                <span class="min-w-0">
                    <span class="block text-[13px] font-semibold leading-tight">{{ __('Answer like before') }}</span>
                    <span class="block text-[11px] leading-snug text-ui-muted">{{ __('The same answer and side as the last time this question came up.') }}</span>
                </span>
                <span class="relative inline-flex justify-self-end">
                    <input type="checkbox" x-model="prefs.like_before" class="peer sr-only">
                    <span class="h-6 w-11 rounded-full bg-ui-line transition peer-checked:bg-club"></span>
                    <span class="absolute start-0.5 top-0.5 size-5 rounded-full bg-white shadow transition peer-checked:translate-x-5"></span>
                </span>
            </label>
            <div class="{{ $row }}">
                <span class="flex items-center justify-center"><x-ui.icon name="swords" class="size-4 text-orange-500" /><x-ui.icon name="shield" class="-ms-0.5 size-4 text-sky-500" /></span>
                <span class="min-w-0">
                    <span class="block text-[13px] font-semibold leading-tight">{{ __('Attack and defence') }}</span>
                    <span class="block text-[11px] leading-snug text-ui-muted" x-text="prefs.sides === 'random' ? @js(__('Half of the answers at random to attack, the rest to defence.')) : @js(__('You choose the sides yourself.'))"></span>
                </span>
                <span class="grid h-9 grid-cols-2 gap-0.5 rounded-lg bg-ui-raised p-0.5" role="radiogroup">
                    <button type="button" role="radio" :aria-checked="prefs.sides === 'keep'" x-on:click="prefs.sides = 'keep'" class="flex items-center justify-center gap-1 rounded-md text-xs font-bold transition" :class="prefs.sides === 'keep' ? 'bg-ui-surface shadow dark:bg-white/10' : 'text-ui-muted'"><x-ui.icon name="hand-raised" variant="micro" class="size-3.5" />{{ __('Myself') }}</button>
                    <button type="button" role="radio" :aria-checked="prefs.sides === 'random'" x-on:click="prefs.sides = 'random'" class="flex items-center justify-center gap-1 rounded-md text-xs font-bold transition" :class="prefs.sides === 'random' ? 'bg-ui-surface shadow dark:bg-white/10' : 'text-ui-muted'"><x-ui.icon name="arrows-right-left" variant="micro" class="size-3.5" />{{ __('Draw') }}</button>
                </span>
            </div>
        </div>
        <p class="px-0.5 text-[11px] text-ui-muted">{{ __('Settings are saved when you press the button.') }}</p>
    </div>
</div>
