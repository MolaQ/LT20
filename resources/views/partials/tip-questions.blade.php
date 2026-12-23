{{--
    Pytania wybranych rozgrywek w kreatorze typowania (Support\Questions): każde rozgrywki mają własny zestaw do 5 pytań.
    Gracz odpowiada Tak albo Nie (ponowny klik cofa odpowiedź, czyli pominięcie) i przy każdej odpowiedzi wybiera
    miecze (atak) albo tarczę (obrona). Kolory obu stron: Kolory strony → Pytania (--q-attack, --q-defense).
    Zwarte wiersze: na szerszym ekranie treść i przyciski w jednej linii, na telefonie przyciski pod treścią.
    2.4.125 (23.12.2026): w karcie rozgrywek obok składu, w jej barwach. Dwa przełączniki o równych przyciskach
    („Tak | Nie” i „Atak | Obrona”), wybrane pole w pełnym kolorze; wiersze rozciągają się do wysokości składu obok,
    legenda w stałym rzędzie na wysokości legendy zegarów pod składem.
    2.4.127: na komputerze karta to siatka o trzech wspólnych rzędach (nagłówek, wiersze, legenda; grid-rows-subgrid),
    więc pytania zaczynają się i kończą tam, gdzie skład. Kolejka i rywal w nagłówku, ramka sparingu i bonus w rzędzie
    legendy. Wiersze dzielą wysokość równo, ale nigdy nie są niższe niż ich treść (długie pytanie nie wychodzi z ramki);
    w wąskiej kolumnie (poniżej 44rem, np. telefon) przyciski schodzą pod treść pytania (zapytanie o kontener na liście
    pytań, nie na sekcji: kontener ma zawieranie układu, a z nim subgrid przestaje działać).
    Po zamknięciu typowania pod każdym pytaniem pasek „jak odpowiadali kibice” (Questions::crowd), a całość
    z odpowiedziami gracza można udostępnić jako obrazek (x-share-image).
--}}
@php
    $active = $this->activeQuestionSet();
    $answers = $this->myAnswers->get($active, collect());
    $questions = $this->questions;
    // Sparing (13.12.2026): w sparingach pytania nie są aktywne, liczy się tylko typ wyniku i skład.
    $friendly = $this->isFriendlySet($active);
    $open = $this->isOpen && ! $friendly;
    $attack = $answers->where('side', 'attack')->count();
    $defense = $answers->where('side', 'defense')->count();
    $settled = $questions->contains(fn ($q) => $q->correct !== null || $q->voided);
    $bonus = $settled ? \App\Support\Questions::bonus($questions, $answers) : null;
    // Odpowiedzi kibiców pokazujemy dopiero po zamknięciu typowania, żeby nikt nie typował pod tłum.
    $crowd = $open ? [] : \App\Support\Questions::crowd($questions->pluck('id'));
    $md = $this->matchday;
    // Podpowiedzi (18.12.2026): poprzednia odpowiedź na to samo pytanie z banku; „Jak poprzednio” dla pytań bez odpowiedzi.
    $previous = $open ? $this->previousAnswers : [];
    $likeBefore = collect($previous)->keys()->reject(fn ($id) => $answers->has($id))->count();
@endphp

@php
    // Przełączniki: ta sama szerokość każdego przycisku; nie wybrane pole lekko podbarwione kolorem tekstu karty.
    $segBox = 'grid grid-cols-2 gap-[3px] rounded-[10px] bg-black/25 p-[3px]';
    $segBtn = 'inline-flex h-9 min-w-0 items-center justify-center gap-1 rounded-lg px-2 text-[13px] font-extrabold transition duration-150 active:scale-95 disabled:cursor-default sm:h-8 sm:text-[12.5px]';
    $segOff = 'bg-[color-mix(in_srgb,currentColor_10%,transparent)] hover:bg-[color-mix(in_srgb,currentColor_18%,transparent)]';
@endphp
<section data-share-target class="flex h-full flex-col gap-2 lg:row-span-3 lg:grid lg:grid-rows-subgrid">
    <div class="flex min-h-8 flex-wrap items-center justify-between gap-2">
        <div class="min-w-0 text-[11px] font-extrabold uppercase tracking-widest">
            {{ __('Questions') }}
            @if ($questions->isNotEmpty() && ! $friendly)
                <span class="ms-1 tabular-nums opacity-80">{{ $answers->count() }}/{{ $questions->count() }}</span>
            @endif
            @if (!$open && $md)
                {{-- Na obrazku widać, której kolejki dotyczą odpowiedzi; w nagłówku, żeby nie spychać pytań niżej niż skład --}}
                <span class="ms-2 text-xs font-semibold normal-case tracking-normal opacity-80">{{ __('Matchday :number', ['number' => $md->number]) }} · {{ $md->opponent }}</span>
            @endif
        </div>
        <span class="flex shrink-0 flex-wrap items-center gap-1.5">
            {{-- Szybkie odpowiedzi (18.12.2026): jak poprzednio i losowy podział na atak i obronę --}}
            @if ($open && $likeBefore > 0)
                <button type="button" wire:click="answerLikeBefore" wire:loading.attr="disabled" wire:target="answerLikeBefore"
                    class="inline-flex h-8 items-center gap-1.5 rounded-full border border-(--c-accent)/60 bg-white/10 px-3 text-xs font-bold transition hover:bg-white/20 active:scale-95">
                    <x-ui.icon name="arrow-path" variant="micro" class="size-3.5" />{{ __('Answer like before') }} <span class="tabular-nums opacity-75">({{ $likeBefore }})</span>
                </button>
            @endif
            @if ($open && $answers->count() > 1)
                <button type="button" wire:click="suggestSplit" wire:loading.attr="disabled" wire:target="suggestSplit" title="{{ __('Half of your answered questions go to attack and the rest to defence, at random.') }}" aria-label="{{ __('Random split') }}"
                    class="grid size-8 place-items-center rounded-full border border-(--c-accent)/60 bg-white/10 transition hover:bg-white/20 active:scale-95">
                    <x-ui.icon name="scale" variant="micro" class="size-4" />
                </button>
            @endif
            @if (!$open && $questions->isNotEmpty())
                <x-share-image :title="__('Questions') . ($md ? ' · ' . __('Matchday :number', ['number' => $md->number]) : '')" />
            @endif
        </span>
    </div>
    @if ($questions->isEmpty())
        @unless ($friendly)
            <p class="flex-1 text-sm opacity-85">{{ __('No questions for this competition in this matchday.') }}</p>
        @else
            <div></div>
        @endunless
    @else
        <div @class(['@container grid flex-1 auto-rows-fr gap-1.5', 'pointer-events-none select-none opacity-35 grayscale' => $friendly]) @if ($friendly) inert aria-hidden="true" @endif>
            @foreach ($questions as $question)
                @php
                    $mine = $answers->get($question->id);
                    $value = $mine ? ($mine->answer ? 'yes' : 'no') : '';
                    $result = match (true) {
                        $question->voided => ['default', __('Voided')],
                        $question->correct === null || !$mine => null,
                        $mine->answer === $question->correct => ['good', __('Hit')],
                        default => ['bad', __('Miss')],
                    };
                    $fans = $crowd[$question->id] ?? null;
                @endphp
                <div wire:key="q-{{ $active }}-{{ $question->id }}"
                    class="grid min-h-11 grid-cols-[1.25rem_minmax(0,1fr)] content-center items-center gap-x-2 gap-y-2 rounded-xl border border-[color-mix(in_srgb,currentColor_15%,transparent)] bg-[color-mix(in_srgb,currentColor_7%,transparent)] px-2.5 py-2 @min-[44rem]:grid-cols-[1.25rem_minmax(0,1fr)_auto] @min-[44rem]:py-1.5">
                    <span class="font-extrabold tabular-nums opacity-70">{{ $loop->iteration }}.</span>
                    <span class="min-w-0 text-[13px] font-semibold leading-snug">
                        {{ $question->text }}
                        @if ($was = $previous[$question->id] ?? null)
                            {{-- Poprzednia odpowiedź na to samo pytanie z banku --}}
                            <span class="block text-[10.5px] font-semibold opacity-70" title="{{ __('Your answer last time') }}">
                                {{ __('Last time') }}: {{ $was['answer'] ? __('Yes') : __('No') }}
                                <x-ui.icon :name="$was['side'] === 'defense' ? 'shield' : 'swords'" variant="micro" class="inline size-3" />
                            </span>
                        @endif
                        @if ($result)
                            <x-ui.chip :variant="$result[0]" class="mt-1">{{ $result[1] }}</x-ui.chip>
                        @elseif ($question->correct !== null)
                            <x-ui.chip class="mt-1">{{ $question->correct ? __('Yes') : __('No') }}</x-ui.chip>
                        @endif
                    </span>
                    {{-- Dwa przełączniki o równych przyciskach: w wąskiej kolumnie pod treścią na całą szerokość, w szerokiej z prawej --}}
                    <div class="col-span-2 grid grid-cols-2 gap-1.5 @min-[44rem]:col-span-1 @min-[44rem]:w-[23.5rem]">
                        <div class="{{ $segBox }}" role="group" aria-label="{{ __('Answer') }}">
                            @foreach (['yes' => ['check', __('Yes'), 'bg-green-600 text-white ring-2 ring-inset ring-green-200'], 'no' => ['x-mark', __('No'), 'bg-red-600 text-white ring-2 ring-inset ring-red-200']] as $option => [$icon, $label, $onClass])
                                <button type="button" wire:click="answerQuestion({{ $question->id }}, '{{ $value === $option ? '' : $option }}')" @disabled(!$open) aria-pressed="{{ $value === $option ? 'true' : 'false' }}"
                                    class="{{ $segBtn }} {{ $value === $option ? $onClass : $segOff }}"><x-ui.icon :name="$icon" variant="micro" class="size-3.5" />{{ $label }}</button>
                            @endforeach
                        </div>
                        {{-- Strona bonusu: atak albo obrona, aktywna dopiero przy pytaniu z odpowiedzią; kolory z panelu (--q-attack, --q-defense) --}}
                        <div class="{{ $segBox }} {{ $mine ? '' : 'pointer-events-none opacity-35' }}" role="group" aria-label="{{ __('Bonus side') }}">
                            @foreach (['attack' => ['swords', __('Attack'), 'var(--q-attack)'], 'defense' => ['shield', __('Defence'), 'var(--q-defense)']] as $side => [$icon, $label, $color])
                                @php $on = $mine && $mine->side === $side; @endphp
                                <button type="button" wire:click="questionSide({{ $question->id }}, '{{ $side }}')" @disabled(!$open || !$mine) aria-pressed="{{ $on ? 'true' : 'false' }}"
                                    @if ($on) style="background: {{ $color }}; box-shadow: inset 0 0 0 2px color-mix(in srgb, white 55%, {{ $color }})" @endif
                                    class="{{ $segBtn }} {{ $on ? 'text-white' : $segOff }}"><x-ui.icon :name="$icon" variant="micro" class="size-3.5" />{{ $label }}</button>
                            @endforeach
                        </div>
                    </div>
                    @if ($fans && $fans['yes'] !== null)
                        {{-- Jak odpowiadali kibice: zielone TAK, czerwone NIE; „Ty” przy odpowiedzi gracza --}}
                        <div class="col-span-2 @min-[44rem]:col-span-3 @min-[44rem]:ps-7">
                            <div class="flex h-1.5 overflow-hidden rounded-full bg-red-500/80" role="img" aria-label="{{ __('Fans') }}: {{ __('Yes') }} {{ $fans['yes'] }}%, {{ __('No') }} {{ 100 - $fans['yes'] }}%">
                                <i class="block h-full bg-green-500" style="width: {{ $fans['yes'] }}%"></i>
                            </div>
                            <div class="mt-0.5 flex justify-between text-[11px] tabular-nums opacity-80">
                                <span @class(['font-bold' => $value === 'yes'])>{{ __('Yes') }} {{ $fans['yes'] }}%@if ($value === 'yes') · {{ __('You') }}@endif</span>
                                <span>{{ trans_choice(':n answer|:n answers', $fans['answers'], ['n' => $fans['answers']]) }}</span>
                                <span @class(['font-bold' => $value === 'no'])>@if ($value === 'no'){{ __('You') }} · @endif{{ __('No') }} {{ 100 - $fans['yes'] }}%</span>
                            </div>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    {{-- Rząd legendy, na wysokości legendy zegarów pod składem: w sparingu ramka „pytania nie są aktywne”, po rozliczeniu bonus --}}
    <div class="flex min-h-12 flex-col justify-center gap-1.5">
        @if ($friendly)
            <div class="flex items-start gap-2.5 rounded-xl bg-black/20 px-3 py-2">
                <x-ui.icon name="hand-raised" class="mt-0.5 size-5 shrink-0" />
                <div>
                    <div class="text-sm font-bold">{{ __('Questions are not active in friendlies') }}</div>
                    <div class="text-xs opacity-90">{{ __('A friendly is decided by your score tip for the match and by the points of your fielded players (attack minus the rival\'s defence). Your score tip is the same for every match of the matchday.') }}</div>
                </div>
            </div>
        @endif
        {{-- Po rozstrzygnięciu: bonus osobno dla ataku i obrony (pudło zeruje tylko swoją stronę) --}}
        @if ($bonus && ! $friendly)
            <div class="flex flex-wrap items-center gap-2 rounded-xl bg-black/20 px-3 py-2 text-sm font-bold">
                <span>{{ __('Question bonus') }}:</span>
                @foreach (['attack' => ['swords', 'var(--q-attack)'], 'defense' => ['shield', 'var(--q-defense)']] as $side => [$icon, $color])
                    @if ($bonus[$side.'_missed'])
                        <span class="inline-flex items-center gap-1 rounded-full bg-red-100 px-2 py-0.5 text-red-800"><x-ui.icon :name="$icon" variant="micro" class="size-3.5" /> 0 · {{ __('miss') }}</span>
                    @else
                        <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-white" style="background: {{ $color }}"><x-ui.icon :name="$icon" variant="micro" class="size-3.5" /> +{{ $bonus[$side] }}</span>
                    @endif
                @endforeach
            </div>
        @endif
        @if ($questions->isNotEmpty() && ! $friendly)
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-[11.5px]">
                <span class="inline-flex items-center gap-1"><x-ui.icon name="swords" variant="micro" class="size-3.5" style="color: var(--q-attack)" /><b>{{ __('Attack') }}</b>: {{ __('a hit gives +1 attack') }}</span>
                <span class="inline-flex items-center gap-1"><x-ui.icon name="shield" variant="micro" class="size-3.5" style="color: var(--q-defense)" /><b>{{ __('Defence') }}</b>: {{ __('a hit gives +1 defence') }}</span>
                <span class="opacity-75">{{ __('A miss wipes the bonus of its side. Click again to take an answer back.') }}</span>
            </div>
        @endif
    </div>
</section>
