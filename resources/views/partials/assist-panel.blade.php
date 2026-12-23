{{--
    Asystent typowania (18.12.2026, tryby automatu dla graczy): domyślnie zwinięty (nagłówek, przycisk i podsumowanie).
    Ustawienia w jednej siatce wierszy (ikona, nazwa, wybór): strategia dla każdej grupy rozgrywek,
    zmęczeni (bateria), pytania jak poprzednio, strony pytań. Jeden przycisk „Uzupełnij wszystko” (Support\PlayerAssist::fillAll).
    Pod nim (21.12.2026) przyciski „Strategia” (rozwija ustawienia) i „Powołania” (menu „Cofnij powołania”: bieżący skład
    albo wszystkie składy po potwierdzeniu; Livewire recall). $recallInfo: label, color, active, all, sets.
    Obok (22.12.2026) „Pytania”: menu „Cofnij odpowiedzi” na tej samej zasadzie (Livewire recallAnswers). $answersInfo: label, color, active, all.
    Grupy rozgrywek (ligi, Puchar Polski, puchary europejskie, Liga Legend, sparingi) zawsze wszystkie, w kolejności
    wypełniania ustawianej strzałkami. Parametry: $prefs (PlayerAssist::prefs), $setNames, $seasonId, $recallInfo, $answersInfo.
--}}
@php
    $strategyOptions = [
        'experience' => ['icon' => 'star', 'tone' => 'text-amber-500', 'label' => __('Most experienced'), 'hint' => __('Star: experience in your club.')],
        'form' => ['icon' => 'fire', 'tone' => 'text-orange-500', 'label' => __('Best form'), 'hint' => __('Flame: experience in your club from the last :count matchdays.', ['count' => \App\Support\Squad::CLUB_FORM_MATCHDAYS])],
        'fitness' => ['battery' => 4, 'label' => __('Best fitness'), 'hint' => __('Fitness at the kickoff first, then form in your club.')],
        'least' => ['icon' => 'arrow-trending-up', 'tone' => 'text-sky-500', 'label' => __('Least experienced'), 'hint' => __('A chance for those who play less often in your club.')],
        'random' => ['icon' => 'arrows-right-left', 'tone' => 'text-violet-500', 'label' => __('Random'), 'hint' => __('A draw from the available players.')],
    ];
    $tiredOptions = [
        'never' => ['battery' => 0, 'label' => __('Never'), 'hint' => __('Tired players are always skipped.')],
        'bots' => ['icon' => 'cpu-chip', 'tone' => 'text-sky-500', 'label' => __('Only against bots'), 'hint' => __('Tired players only where your rival is a bot.')],
        'last' => ['battery' => 2, 'label' => __('When others are missing'), 'hint' => __('First the rested players, the tired ones fill the gaps.')],
        'always' => ['battery' => 4, 'label' => __('Like everybody else'), 'hint' => __('The strategy decides, tiredness does not matter.')],
    ];
    $baseColors = \App\Support\PlayerCompetitions::colors((int) auth()->id(), (int) $seasonId);
    $groups = [];
    foreach (\App\Support\PlayerAssist::GROUPS as $group) {
        $type = \App\Enums\CompetitionType::tryFrom($group);
        $groups[$group] = [
            'label' => $group === 'friendly' ? __('Friendlies') : ($setNames[$group] ?? $type?->scoreSetLabel() ?? $group),
            'color' => $group === 'friendly' ? \App\Support\Friendlies::COLORS : ($baseColors[$group] ?? ['league' => 'league_1', 'cup' => 'cup', 'champions' => 'champions', 'legends' => 'legends'][$group]),
        ];
    }
    $alpinePrefs = $prefs;
    $alpinePrefs['sets'] = [];
    foreach ($groups as $group => $info) {
        $alpinePrefs['sets'][$group] = $prefs['sets'][$group] ?? 'experience';
    }
    $row = 'grid grid-cols-[1.75rem_minmax(0,1fr)_minmax(0,11rem)] items-center gap-2.5 rounded-xl border border-ui-line bg-ui-surface px-2.5 py-2 shadow-sm';
@endphp

<div x-data="{ prefs: @js($alpinePrefs), open: false, menu: null, recall: null, move(group, step) { const i = this.prefs.order.indexOf(group); const j = i + step; if (i < 0 || j < 0 || j >= this.prefs.order.length) return; this.prefs.order.splice(i, 1); this.prefs.order.splice(j, 0, group) } }" class="rounded-2xl border border-club/25 bg-gradient-to-br from-club/[0.07] to-transparent">
    {{-- Nagłówek: ikona, nazwa i opis w jednej kolumnie, przycisk po prawej (na telefonie pod spodem na całą szerokość) --}}
    {{-- Telefon (2.4.125): zwarty, ikona, nazwa i przycisk w jednym rzędzie, pod spodem trzy równe przyciski --}}
    <div class="grid grid-cols-[2.25rem_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2.5 p-3">
        <span class="grid size-9 place-items-center rounded-xl bg-club text-club-ink shadow-sm"><x-ui.icon name="sparkles" variant="mini" class="size-5" /></span>
        <div class="min-w-0">
            <div class="text-sm font-bold leading-tight">{{ __('Tipping assistant') }}</div>
            <div class="hidden text-[11px] leading-snug text-ui-muted sm:block">{{ __('One click: free places in the line-ups and empty questions. Your choices stay.') }}</div>
        </div>
        <button type="button" x-on:click="$wire.assistFill(prefs)" wire:loading.attr="disabled" wire:target="assistFill"
            class="inline-flex h-10 items-center justify-center gap-1.5 rounded-xl bg-club px-3 text-sm font-bold text-club-ink shadow-sm transition active:scale-95 disabled:opacity-60 sm:px-4">
            <x-ui.icon name="sparkles" variant="micro" class="size-4" wire:loading.remove wire:target="assistFill" />
            <x-ui.icon name="arrow-path" variant="micro" class="size-4 animate-spin" wire:loading wire:target="assistFill" />
            <span class="sm:hidden">{{ __('Fill in') }}</span><span class="hidden sm:inline">{{ __('Fill in everything') }}</span>
        </button>

        {{-- Strategia i Powołania (21.12.2026): dwa wyraźne przyciski zamiast samego podsumowania z „Ustawieniami” --}}
        <div class="relative col-span-3 grid grid-cols-3 gap-2 sm:grid-cols-[minmax(0,1fr)_auto_auto]">
            {{-- Strategia: ikony strategii każdej grupy rozgrywek w ustalonej kolejności; klik rozwija ustawienia --}}
            <button type="button" x-on:click="open = !open; menu = null; recall = null" :aria-expanded="open"
                class="flex h-10 min-w-0 items-center justify-center gap-1.5 rounded-xl border-2 border-club/50 bg-ui-surface px-2 text-[13px] font-bold text-club shadow-sm transition hover:border-club sm:justify-start sm:px-2.5"
                :class="open && 'border-club ring-2 ring-club/30'">
                <x-ui.icon name="adjustments-horizontal" class="size-[18px]" />
                <span class="shrink-0">{{ __('Strategy') }}</span>
                <span class="hidden min-w-0 items-center gap-0.5 overflow-hidden sm:flex">
                    @foreach ($groups as $group => $info)
                        <span class="flex" :style="'order:' + prefs.order.indexOf('{{ $group }}')">
                            @foreach ($strategyOptions as $value => $option)
                                @if (isset($option['battery']))
                                    <span x-show="prefs.sets['{{ $group }}'] === '{{ $value }}'" class="inline-flex"><x-battery :bars="$option['battery']" class="!h-2.5 !w-[18px]" /></span>
                                @else
                                    <x-ui.icon :name="$option['icon']" variant="micro" class="size-3 {{ $option['tone'] }}" x-show="prefs.sets['{{ $group }}'] === '{{ $value }}'" />
                                @endif
                            @endforeach
                        </span>
                    @endforeach
                </span>
                <x-ui.icon name="chevron-down" variant="micro" class="hidden size-4 shrink-0 transition sm:ms-auto sm:block" ::class="open && 'rotate-180'" />
            </button>

            {{-- Powołania: menu „Cofnij powołania” (bieżący skład od razu, wszystkie składy po potwierdzeniu) --}}
            <div x-on:click.outside="recall === 'menu' && (recall = null)" x-on:keydown.escape.window="recall === 'menu' && (recall = null)">
            <button type="button" x-on:click="recall = recall === 'menu' ? null : 'menu'; menu = null" :aria-expanded="recall === 'menu'"
                class="flex h-10 w-full min-w-0 items-center justify-center gap-1.5 rounded-xl border-2 px-2 text-[13px] font-bold shadow-sm transition sm:px-3"
                :class="recall === 'menu' || recall === 'confirm' ? 'border-bad bg-bad/10 text-bad' : 'border-ui-line bg-ui-surface hover:border-club/40'">
                <x-ui.icon name="user-group" class="size-[18px]" />{{ __('Call-ups') }}
                <x-ui.icon name="chevron-down" variant="micro" class="hidden size-3.5 opacity-60 transition sm:block" ::class="recall === 'menu' && 'rotate-180'" />
            </button>
            <div x-show="recall === 'menu'" x-cloak x-transition.opacity.duration.100ms
                class="absolute end-0 top-[calc(100%+6px)] z-30 w-[min(19rem,100%)] overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-2xl">
                <div class="px-3 pb-1 pt-2.5 text-[11px] font-bold uppercase tracking-wide text-ui-muted">{{ __('Undo call-ups') }}</div>
                <button type="button" x-on:click="recall = null; $wire.recall('active')" @disabled(!$recallInfo['label'] || $recallInfo['active'] === 0)
                    class="flex w-full items-center gap-3 px-3 py-2.5 text-left transition hover:bg-ui-raised disabled:cursor-default disabled:opacity-50 disabled:hover:bg-transparent">
                    <span class="comp-chip grid size-8 shrink-0 place-items-center rounded-lg" style="{{ \App\Support\CompetitionColors::style($recallInfo['color']) }}"><x-ui.icon name="user-minus" variant="micro" class="size-4" /></span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-[13px] font-semibold">{{ __('Current line-up') }}</span>
                        <span class="block truncate text-[11px] text-ui-muted">{{ $recallInfo['label'] }} · {{ trans_choice(':count footballer|:count footballers', $recallInfo['active'], ['count' => $recallInfo['active']]) }}</span>
                    </span>
                </button>
                <button type="button" x-on:click="recall = 'confirm'" @disabled($recallInfo['all'] === 0)
                    class="flex w-full items-center gap-3 px-3 py-2.5 text-left transition hover:bg-ui-raised disabled:cursor-default disabled:opacity-50 disabled:hover:bg-transparent">
                    <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-bad/10 text-bad"><x-ui.icon name="user-group" variant="micro" class="size-4" /></span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-[13px] font-semibold">{{ __('All line-ups') }}</span>
                        <span class="block text-[11px] text-ui-muted">{{ trans_choice(':count competition|:count competitions', $recallInfo['sets'], ['count' => $recallInfo['sets']]) }} · {{ trans_choice(':count footballer|:count footballers', $recallInfo['all'], ['count' => $recallInfo['all']]) }}</span>
                    </span>
                </button>
                <div class="border-t border-ui-line px-3 py-2 text-[11px] leading-snug text-ui-muted">{{ __('Answers to the questions stay. Fitness of the players does not change.') }}</div>
            </div>
            </div>

            {{-- Pytania (22.12.2026): menu „Cofnij odpowiedzi” na wzór „Powołań” (bieżące rozgrywki od razu, wszystkie po potwierdzeniu) --}}
            <div x-on:click.outside="recall === 'qmenu' && (recall = null)" x-on:keydown.escape.window="recall === 'qmenu' && (recall = null)">
            <button type="button" x-on:click="recall = recall === 'qmenu' ? null : 'qmenu'; menu = null" :aria-expanded="recall === 'qmenu'"
                class="flex h-10 w-full min-w-0 items-center justify-center gap-1.5 rounded-xl border-2 px-2 text-[13px] font-bold shadow-sm transition sm:px-3"
                :class="recall === 'qmenu' || recall === 'qconfirm' ? 'border-bad bg-bad/10 text-bad' : 'border-ui-line bg-ui-surface hover:border-club/40'">
                <x-ui.icon name="question-mark-circle" class="size-[18px]" />{{ __('Questions') }}
                <x-ui.icon name="chevron-down" variant="micro" class="hidden size-3.5 opacity-60 transition sm:block" ::class="recall === 'qmenu' && 'rotate-180'" />
            </button>
            <div x-show="recall === 'qmenu'" x-cloak x-transition.opacity.duration.100ms
                class="absolute end-0 top-[calc(100%+6px)] z-30 w-[min(19rem,100%)] overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-2xl">
                <div class="px-3 pb-1 pt-2.5 text-[11px] font-bold uppercase tracking-wide text-ui-muted">{{ __('Undo answers') }}</div>
                <button type="button" x-on:click="recall = null; $wire.recallAnswers('active')" @disabled(!$answersInfo['label'] || $answersInfo['active'] === 0)
                    class="flex w-full items-center gap-3 px-3 py-2.5 text-left transition hover:bg-ui-raised disabled:cursor-default disabled:opacity-50 disabled:hover:bg-transparent">
                    <span class="comp-chip grid size-8 shrink-0 place-items-center rounded-lg" style="{{ \App\Support\CompetitionColors::style($answersInfo['color']) }}"><x-ui.icon name="question-mark-circle" variant="micro" class="size-4" /></span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-[13px] font-semibold">{{ __('Current competition') }}</span>
                        <span class="block truncate text-[11px] text-ui-muted">{{ $answersInfo['label'] }} · {{ trans_choice(':count answer|:count answers', $answersInfo['active'], ['count' => $answersInfo['active']]) }}</span>
                    </span>
                </button>
                <button type="button" x-on:click="recall = 'qconfirm'" @disabled($answersInfo['all'] === 0)
                    class="flex w-full items-center gap-3 px-3 py-2.5 text-left transition hover:bg-ui-raised disabled:cursor-default disabled:opacity-50 disabled:hover:bg-transparent">
                    <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-bad/10 text-bad"><x-ui.icon name="question-mark-circle" variant="micro" class="size-4" /></span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-[13px] font-semibold">{{ __('All questions') }}</span>
                        <span class="block text-[11px] text-ui-muted">{{ trans_choice(':count answer|:count answers', $answersInfo['all'], ['count' => $answersInfo['all']]) }}</span>
                    </span>
                </button>
                <div class="border-t border-ui-line px-3 py-2 text-[11px] leading-snug text-ui-muted">{{ __('Answers and bonus sides are removed. Line-ups stay.') }}</div>
            </div>
            </div>
        </div>

        {{-- Podsumowanie pozostałych ustawień: kondycja i pytania --}}
        <div class="col-span-2 -mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 px-0.5 text-[11px] text-ui-muted sm:col-span-3">
            @foreach ($tiredOptions as $value => $option)
                <span x-show="prefs.tired === '{{ $value }}'" class="flex items-center gap-1.5"><x-battery :bars="2" class="!h-2.5 !w-[18px]" />{{ __('Tired: :option', ['option' => \Illuminate\Support\Str::lower($option['label'])]) }}</span>
            @endforeach
            <span x-show="prefs.like_before" class="flex items-center gap-1"><x-ui.icon name="arrow-path" variant="micro" class="size-3.5 text-club" />{{ __('Answer like before') }}</span>
            <span x-show="prefs.sides === 'random'" class="flex items-center gap-1"><x-ui.icon name="swords" class="size-3.5 text-orange-500" /><x-ui.icon name="shield" class="-ms-1 size-3.5 text-sky-500" />{{ __('Random sides') }}</span>
        </div>
    </div>

    {{-- Potwierdzenie cofnięcia wszystkich powołań --}}
    <div x-show="recall === 'confirm'" x-cloak class="mx-3 mb-3 rounded-xl border border-bad/40 bg-bad/[0.07] p-3">
        <div class="flex items-start gap-2">
            <x-ui.icon name="exclamation-triangle" variant="mini" class="mt-0.5 size-5 text-bad" />
            <div class="min-w-0">
                <div class="text-[13px] font-bold">{{ __('Undo all call-ups?') }}</div>
                <div class="text-[11px] leading-snug text-ui-muted">{{ trans_choice('You recall :count player from all line-ups. You can build new ones right away, e.g. with “Fill in everything”.|You recall :count players from all line-ups. You can build new ones right away, e.g. with “Fill in everything”.', $recallInfo['all'], ['count' => $recallInfo['all']]) }}</div>
            </div>
        </div>
        <div class="mt-2.5 grid grid-cols-2 gap-2">
            <button type="button" x-on:click="recall = null" class="h-9 rounded-lg border border-ui-line bg-ui-surface text-[13px] font-bold">{{ __('Cancel') }}</button>
            <button type="button" x-on:click="recall = null; $wire.recall('all')" wire:loading.attr="disabled" wire:target="recall"
                class="flex h-9 items-center justify-center gap-1.5 rounded-lg bg-bad text-[13px] font-bold text-white disabled:opacity-60">
                <x-ui.icon name="user-minus" variant="micro" class="size-4" />{{ __('Recall :count', ['count' => $recallInfo['all']]) }}
            </button>
        </div>
    </div>

    {{-- Potwierdzenie cofnięcia wszystkich odpowiedzi --}}
    <div x-show="recall === 'qconfirm'" x-cloak class="mx-3 mb-3 rounded-xl border border-bad/40 bg-bad/[0.07] p-3">
        <div class="flex items-start gap-2">
            <x-ui.icon name="exclamation-triangle" variant="mini" class="mt-0.5 size-5 text-bad" />
            <div class="min-w-0">
                <div class="text-[13px] font-bold">{{ __('Undo all answers?') }}</div>
                <div class="text-[11px] leading-snug text-ui-muted">{{ trans_choice('You remove :count answer from all questions of this matchday. You can answer again right away, e.g. with “Fill in everything”.|You remove :count answers from all questions of this matchday. You can answer again right away, e.g. with “Fill in everything”.', $answersInfo['all'], ['count' => $answersInfo['all']]) }}</div>
            </div>
        </div>
        <div class="mt-2.5 grid grid-cols-2 gap-2">
            <button type="button" x-on:click="recall = null" class="h-9 rounded-lg border border-ui-line bg-ui-surface text-[13px] font-bold">{{ __('Cancel') }}</button>
            <button type="button" x-on:click="recall = null; $wire.recallAnswers('all')" wire:loading.attr="disabled" wire:target="recallAnswers"
                class="flex h-9 items-center justify-center gap-1.5 rounded-lg bg-bad text-[13px] font-bold text-white disabled:opacity-60">
                <x-ui.icon name="question-mark-circle" variant="micro" class="size-4" />{{ __('Undo :count', ['count' => $answersInfo['all']]) }}
            </button>
        </div>
    </div>

    <div x-show="open" x-cloak class="space-y-3 border-t border-ui-line/70 p-3">
        {{-- Skład: strategia dla każdej grupy rozgrywek i kolejność wypełniania --}}
        <div class="space-y-1.5">
            <div class="flex items-center gap-1.5 px-0.5 text-[11px] font-bold uppercase tracking-wide text-ui-muted"><x-ui.icon name="user-group" variant="micro" class="size-3.5" />{{ __('Line-ups') }}</div>
            <div class="flex items-center gap-1.5 px-0.5 pt-1 text-[11px] text-ui-muted"><x-ui.icon name="arrows-up-down" variant="micro" class="size-3.5" />{{ __('Order: players go first to the competitions at the top.') }}</div>
            <div class="flex flex-col gap-1.5">
                @foreach ($groups as $group => $info)
                    <div class="grid grid-cols-[1.5rem_1.75rem_minmax(0,1fr)_minmax(0,9.5rem)] items-center gap-2 rounded-xl border border-ui-line bg-ui-surface py-2 pe-2.5 ps-1.5 shadow-sm sm:grid-cols-[1.5rem_1.75rem_minmax(0,1fr)_minmax(0,11rem)]"
                        :style="'order:' + prefs.order.indexOf('{{ $group }}')" wire:key="assist-group-{{ $group }}">
                        {{-- Strzałki kolejności (na telefonie łatwiejsze niż przeciąganie) --}}
                        <span class="flex flex-col">
                            <button type="button" x-on:click="move('{{ $group }}', -1)"
                                :disabled="prefs.order.indexOf('{{ $group }}') === 0" class="grid h-4 place-items-center rounded text-ui-muted hover:text-club disabled:opacity-25" aria-label="{{ __('Move up') }}"><x-ui.icon name="chevron-up" variant="micro" class="size-4" /></button>
                            <button type="button" x-on:click="move('{{ $group }}', 1)"
                                :disabled="prefs.order.indexOf('{{ $group }}') === prefs.order.length - 1" class="grid h-4 place-items-center rounded text-ui-muted hover:text-club disabled:opacity-25" aria-label="{{ __('Move down') }}"><x-ui.icon name="chevron-down" variant="micro" class="size-4" /></button>
                        </span>
                        <span class="comp-chip grid size-6 place-items-center justify-self-center rounded-md" style="{{ \App\Support\CompetitionColors::style($info['color']) }}"><x-ui.icon :name="$group === 'friendly' ? 'hand-raised' : 'trophy'" variant="micro" class="size-3.5" /></span>
                        <span class="min-w-0 truncate text-[13px] font-semibold">{{ $info['label'] }}</span>
                        @include('partials.assist-dropdown', ['model' => "prefs.sets['".$group."']", 'menuKey' => 'set-'.$group, 'options' => $strategyOptions, 'compact' => true])
                    </div>
                @endforeach
            </div>
        </div>

        {{-- Kondycja: zmęczeni (żółta bateria w chwili gwizdka) --}}
        <div class="space-y-1.5">
            <div class="flex items-center gap-1.5 px-0.5 text-[11px] font-bold uppercase tracking-wide text-ui-muted"><x-battery :bars="2" class="!h-2.5 !w-[18px]" />{{ __('Fitness') }}</div>
            <div class="{{ $row }}">
                <span></span>
                <span class="min-w-0">
                    <span class="flex items-center gap-1" title="{{ __('Counted at the kickoff. Resting players are never picked.') }}"><x-battery :bars="1" /><x-battery :bars="2" /><x-battery :bars="3" /></span>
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
