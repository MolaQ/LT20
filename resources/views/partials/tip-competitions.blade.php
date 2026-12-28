{{--
    „Twoje rozgrywki” obok wyniku: kafelek na każde rozgrywki gracza w sezonie, po dwa w wierszu (na wąskim telefonie
    jeden, 19.11.2026: w dwóch kolumnach nazwy i podpisy były ucięte do kilku liter), z etapem albo miejscem.
    Rozgrywki, w których gracz jeszcze gra: klik wybiera je dla składu i pytań, na kafelku wystawieni zawodnicy i odpowiedzi.
    Rozgrywki, z których odpadł, i typy, w których nie gra: w ich miejscu sparing w tym typie rozgrywek, a bez sparingu
    wyszarzone wolne miejsce z „Umów sparing” (dołącza do puli, 16.12.2026, competitionTiles).
    16.11.2026: wyraźniej, że to przełącznik (ludzie nie wiedzieli, że poza Ekstraklasą trzeba ustawić też inne rozgrywki):
    nagłówek z liczbą rozgrywek, na wybranym kafelku „Teraz ustawiasz”, na pozostałych „Do ustawienia” albo „Ustawione”.
    18.11.2026: kafelki na całą wysokość obok okna wyniku, w każdym skład, suma doświadczenia, średnia forma
    i ikona na każde pytanie (miecze atak, tarcza obrona, znak zapytania bez odpowiedzi); braki jako bursztynowa plakietka
    zamiast żółtej ramki. Blok można udostępnić obrazkiem.
    2.4.130: stały układ kafelka (nazwa w dwóch liniach, opis w dwóch, pod spodem pola i rząd pytań, także w sparingu
    jako „bez pytań”), więc pola stoją na tej samej wysokości we wszystkich kafelkach. Przy wąskim kafelku (zapytanie
    o kontener) plakietka zostaje samą ikoną, a podpisy pól chowają się (ikona i dymek mówią, co to za pole).
--}}
@php
    $active = $this->activeQuestionSet();
    $lines = collect($this->setStatus)->keyBy('set');
@endphp
<div id="tip-competitions" data-share-target class="flex flex-1 scroll-mt-24 flex-col gap-3">
    @php
        // Sparing (27.11.2026) zajmuje wolny typ rozgrywek: kafelek rozgrywek, z których gracz odpadł, zostaje wyszarzony.
        $friendlySets = [...$this->friendlies->keys()->all(), ...$this->waitingFriendlies];
        $isPlaying = fn ($e) => isset($this->questionSets[$e['type']->scoreSet()->value]) && (($e['friendly'] ?? false) || ! in_array($e['type']->scoreSet()->value, $friendlySets, true));
        $playingCount = collect($this->competitionTiles)->filter($isPlaying)->count();
    @endphp
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            <x-ui.heading size="lg">{{ __('Your competitions') }}</x-ui.heading>
            <x-ui.text class="text-sm">
                {{ $playingCount > 1 ? __('Click a tile to set its squad and questions.') : __('Pick a competition, then its squad and its questions.') }}
                {{ __('Everything saves automatically.') }}
            </x-ui.text>
        </div>
        <x-share-image :title="__('Your competitions').' · '.__('Matchday :number', ['number' => $this->matchday?->number])" class="text-ui-muted" />
    </div>
    <div class="grid flex-1 auto-rows-fr grid-cols-1 gap-2.5 min-[480px]:grid-cols-2">
        @foreach ($this->competitionTiles as $entry)
            @if (! empty($entry['free']))
                {{-- Wolne miejsce bez sparingu (16.12.2026): wyszarzony kafelek, „Umów sparing” dołącza do puli --}}
                <div wire:key="tip-comp-{{ $entry['competition_id'] }}"
                    class="flex min-w-0 flex-col items-start justify-between gap-2 rounded-xl border-2 border-dashed border-ui-line bg-ui-raised/60 px-3 py-3 text-ui-muted">
                    <span class="flex w-full items-center justify-between gap-2">
                        <span class="min-w-0 truncate text-sm font-semibold" title="{{ $entry['name'] }}">{{ $entry['name'] }}</span>
                        <span class="shrink-0 rounded-full bg-ui-surface px-2 py-px text-[11px] font-bold uppercase tracking-wide">{{ __('Free slot') }}</span>
                    </span>
                    <span class="w-full text-xs">{{ $entry['status'] }}</span>
                    {{-- Puste pola składu, jak na kafelkach rozgrywek --}}
                    <span class="grid w-full grid-cols-3 gap-1.5 opacity-60" aria-hidden="true">
                        @foreach ([__('Squad'), __('Exp.'), __('Fitness')] as $statLabel)
                            <span class="min-w-0 rounded-lg border border-dashed border-ui-line px-2 py-1.5">
                                <span class="block truncate text-[11px] font-bold uppercase tracking-wide">{{ $statLabel }}</span>
                                <span class="block text-sm font-bold">–</span>
                            </span>
                        @endforeach
                    </span>
                    {{-- 28.12.2026: dopisanie do puli (tylko gracz spoza puli) oraz losowanie i wybór rywala od razu, bez strony sparingów --}}
                    <span class="flex w-full flex-wrap items-center gap-2">
                        @if (! auth()->user()?->friendly_pool)
                            <button type="button" wire:click="joinFriendlyPool" wire:loading.attr="disabled"
                                class="comp-chip ui-shimmer inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-bold shadow-sm transition hover:-translate-y-0.5"
                                style="{{ \App\Support\CompetitionColors::style(\App\Support\Friendlies::COLORS) }}">
                                <x-ui.icon name="sparkles" variant="micro" class="size-3.5" />{{ __('Join the friendly pool') }}
                            </button>
                        @else
                            <span class="w-full text-xs">{{ __('You are in the pool: it assigns a rival when this is the next matchday.') }}</span>
                        @endif
                        <button type="button" x-on:click="$dispatch('friendly-draw', { matchday: {{ (int) $this->matchday?->id }} })" class="text-xs font-semibold text-club underline-offset-2 hover:underline">{{ __('Draw a rival now') }}</button>
                        <button type="button" x-on:click="$dispatch('friendly-pick', { matchday: {{ (int) $this->matchday?->id }} })" class="text-xs font-semibold text-club underline-offset-2 hover:underline">{{ __('Pick from the list') }}</button>
                    </span>
                </div>
                @continue
            @endif
            @php
                $setValue = $entry['type']->scoreSet()->value;
                $playing = $isPlaying($entry);
                $isActive = $playing && $setValue === $active;
                $line = $lines->get($setValue);
                // W sparingach pytania nie są aktywne (13.12.2026).
                $questions = ($entry['friendly'] ?? false) ? 0 : count($line['questions'] ?? []);
            @endphp
            @php $soon = str_starts_with((string) $entry['competition_id'], 'friendly-soon-'); @endphp
            @if ($soon)
                {{-- Miejsce z puli bez rywala (28.12.2026): pod kafelkiem losowanie i wybór rywala od razu --}}
                <div wire:key="tip-soon-{{ $setValue }}" class="flex min-w-0 flex-col gap-1.5">
            @endif
            <button type="button" @if ($playing) wire:click="pickSet('{{ $setValue }}')" @else disabled @endif wire:key="tip-comp-{{ $entry['competition_id'] }}"
                style="{{ \App\Support\CompetitionColors::style($entry['trophy']) }}" @if ($isActive) aria-current="true" @endif
                @class([
                    'comp-chip @container flex min-w-0 flex-col items-start gap-2 rounded-xl px-3 py-3 text-start transition duration-200',
                    'shadow-md ring-2 ring-club/70' => $isActive,
                    'cursor-pointer opacity-90 ring-1 ring-black/10 hover:-translate-y-0.5 hover:opacity-100 hover:shadow-md active:scale-[.98] dark:ring-white/15' => $playing && !$isActive,
                    'cursor-default opacity-40 grayscale' => !$playing,
                    'flex-1' => $soon,
                ])>
                @php
                    $ready = count($line['players'] ?? []) > 0;
                    $answered = $line['summary']['answered'] ?? 0;
                    // Brak składu albo nie wszystkie pytania: bursztynowa plakietka z tym, czego brakuje.
                    $missing = !$ready ? __('No squad') : ($questions > 0 && $answered < $questions ? __('Questions :done/:all', ['done' => $answered, 'all' => $questions]) : null);
                @endphp
                <span class="flex w-full items-start justify-between gap-2">
                    <span class="line-clamp-2 min-h-[2lh] min-w-0 text-sm font-semibold leading-snug" title="{{ $entry['name'] }}">{{ $entry['name'] }}</span>
                    @if ($playing)
                        <span title="{{ $isActive ? __('Now setting') : ($missing ?: __('Set')) }}" @class([
                            'flex shrink-0 items-center gap-1 whitespace-nowrap rounded-full px-2 py-px text-[11px] font-bold uppercase tracking-wide [&>span]:hidden @min-[17rem]:[&>span]:inline',
                            'bg-white text-zinc-900' => $isActive,
                            'bg-amber-400 text-amber-950' => !$isActive && $missing,
                            'bg-black/25' => !$isActive && !$missing,
                        ])>
                            @if ($isActive)
                                <x-ui.icon name="pencil" variant="micro" class="size-3" /><span>{{ __('Now setting') }}</span>
                            @elseif ($missing)
                                <x-ui.icon name="exclamation-circle" variant="micro" class="size-3" /><span>{{ $missing }}</span>
                            @else
                                <x-ui.icon name="check" variant="micro" class="size-3" /><span>{{ __('Set') }}</span>
                            @endif
                        </span>
                    @endif
                </span>
                <span class="line-clamp-2 min-h-[2lh] w-full text-xs leading-snug opacity-90" title="{{ $entry['status'] }}">{{ $entry['status'] ?: '—' }}</span>
                {{-- Odstęp: pola i pytania zawsze przy dole kafelka --}}
                <span class="-mt-2 flex-1"></span>
                @if ($playing)
                    {{-- Skład, suma doświadczenia w klubie gracza i kondycja (średnia kresek baterii wystawionych w chwili gwizdka) --}}
                    <span class="grid w-full grid-cols-3 gap-1.5 tabular-nums">
                        @foreach ([
                            [__('Squad'), 'user-group', count($line['players'] ?? []).'/'.($line['max'] ?? 0)],
                            [__('Exp.'), 'star', \App\Support\ClubStats::experience($line['experience'] ?? 0)],
                            [__('Fitness'), 'battery', isset($line['fitness']) ? \App\Support\ClubStats::experience($line['fitness']).'/4' : '–'],
                        ] as [$statLabel, $statIcon, $statValue])
                            <span class="min-w-0 rounded-lg bg-black/20 px-2 py-1.5" title="{{ $statLabel }}">
                                <span class="hidden truncate text-[10.5px] font-bold uppercase opacity-75 @min-[16rem]:block">{{ $statLabel }}</span>
                                <span class="flex items-center gap-1 text-sm font-bold">
                                    @if ($statIcon === 'battery')
                                        <x-battery :bars="isset($line['fitness']) ? (int) floor($line['fitness']) : 4" />
                                    @else
                                        <x-ui.icon :name="$statIcon" variant="micro" class="size-3.5 shrink-0" />
                                    @endif
                                    {{ $statValue }}
                                </span>
                            </span>
                        @endforeach
                    </span>
                    @if (! $questions)
                        {{-- Sparing albo rozgrywki bez pytań: rząd tej samej wysokości, żeby pola stały jak w innych kafelkach --}}
                        <span class="flex min-h-6 w-full items-center justify-between gap-2">
                            <span class="text-[11px] font-bold uppercase tracking-wider opacity-75">{{ __('Questions') }}</span>
                            <span class="text-[11px] font-semibold opacity-70">{{ ($entry['friendly'] ?? false) ? __('not in friendlies') : '–' }}</span>
                        </span>
                    @else
                        {{-- Pytania: ikona na każde (miecze atak, tarcza obrona, znak zapytania bez odpowiedzi) --}}
                        <span class="flex min-h-6 w-full items-center justify-between gap-2">
                            <span class="min-w-0 truncate text-[11px] font-bold uppercase tracking-wider opacity-75">{{ __('Questions') }}</span>
                            {{-- 28.12.2026: zawsze w jednym rzędzie (pięć pytań), na wąskim kafelku mniejsze ikony i odstępy --}}
                            <span class="flex shrink-0 flex-nowrap justify-end gap-1 @max-[16.5rem]:gap-0.5 [&>span]:shrink-0 @max-[16.5rem]:[&>span]:size-5">
                                @foreach ($line['questions'] as $side)
                                    @if ($side === 'attack')
                                        <span class="grid size-6 place-items-center rounded-md text-white shadow-sm" style="background: var(--q-attack)" title="{{ __('Attack') }}"><x-ui.icon name="swords" variant="micro" class="size-3.5" /></span>
                                    @elseif ($side === 'defense')
                                        <span class="grid size-6 place-items-center rounded-md text-white shadow-sm" style="background: var(--q-defense)" title="{{ __('Defence') }}"><x-ui.icon name="shield" variant="micro" class="size-3.5" /></span>
                                    @else
                                        <span class="grid size-6 place-items-center rounded-md border-[1.5px] border-dashed border-current/60 text-[11px] font-bold opacity-80" title="{{ __('No answer') }}">?</span>
                                    @endif
                                @endforeach
                            </span>
                        </span>
                    @endif
                @else
                    <span class="rounded-full bg-black/25 px-2 py-px text-[11px] font-semibold">{{ __('You are out') }}</span>
                @endif
            </button>
            @if ($soon)
                    <span class="flex flex-wrap items-center gap-2 px-1">
                        <button type="button" x-on:click="$dispatch('friendly-draw', { matchday: {{ (int) $this->matchday?->id }} })"
                            class="comp-chip inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-bold shadow-sm"
                            style="{{ \App\Support\CompetitionColors::style(\App\Support\Friendlies::COLORS) }}">
                            <x-ui.icon name="sparkles" variant="micro" class="size-3.5" />{{ __('Draw a rival now') }}
                        </button>
                        <button type="button" x-on:click="$dispatch('friendly-pick', { matchday: {{ (int) $this->matchday?->id }} })" class="text-xs font-semibold text-club underline-offset-2 hover:underline">{{ __('Pick from the list') }}</button>
                    </span>
                </div>
            @endif
        @endforeach
    </div>
</div>
