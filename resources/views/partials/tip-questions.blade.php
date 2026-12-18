{{--
    Pytania wybranych rozgrywek w kreatorze typowania (Support\Questions): każde rozgrywki mają własny zestaw do 5 pytań.
    Gracz odpowiada Tak albo Nie (ponowny klik cofa odpowiedź, czyli pominięcie) i przy każdej odpowiedzi wybiera
    miecze (atak) albo tarczę (obrona). Kolory obu stron: Kolory strony → Pytania (--q-attack, --q-defense).
    Zwarte wiersze: na szerszym ekranie treść i przyciski w jednej linii, na telefonie przyciski pod treścią.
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

<section data-share-target class="flex flex-col gap-2.5 rounded-2xl border border-ui-line bg-ui-surface p-4">
    <div class="flex items-baseline justify-between gap-2">
        <x-ui.heading>{{ __('Questions') }} <span class="font-normal text-ui-muted">· {{ $this->questionSets[$active]['label'] ?? '' }}</span></x-ui.heading>
        <span class="flex shrink-0 items-center gap-2">
            @if ($questions->isNotEmpty())
                <span class="text-xs font-semibold tabular-nums text-ui-muted">{{ $answers->count() }}/{{ $questions->count() }}</span>
            @endif
            @if (!$open && $questions->isNotEmpty())
                <x-share-image :title="__('Questions') . ($md ? ' · ' . __('Matchday :number', ['number' => $md->number]) : '')" class="text-ui-muted" />
            @endif
        </span>
    </div>
    @if (!$open && $md)
        {{-- Na obrazku widać, której kolejki dotyczą odpowiedzi --}}
        <div class="-mt-1.5 text-xs text-ui-muted">{{ __('Matchday :number', ['number' => $md->number]) }} · {{ $md->opponent }}</div>
    @endif

    @if ($friendly)
        <div class="comp-banner rounded-xl p-3" style="{{ \App\Support\CompetitionColors::style(\App\Support\Friendlies::COLORS) }}">
            <div class="relative z-10 flex items-start gap-3">
                <x-ui.icon name="hand-raised" class="mt-0.5 size-6 shrink-0" />
                <div>
                    <div class="text-sm font-bold">{{ __('Questions are not active in friendlies') }}</div>
                    <div class="text-xs opacity-90">{{ __('A friendly is decided by your score tip for the match and by the points of your fielded players (attack minus the rival\'s defence). Your score tip is the same for every match of the matchday.') }}</div>
                </div>
            </div>
        </div>
    @endif

    @if ($friendly && $questions->isNotEmpty())
        <div class="pointer-events-none select-none" style="opacity: .35; filter: grayscale(1)" inert aria-hidden="true">
    @endif
    @if ($questions->isEmpty())
        @unless ($friendly)
            <x-ui.text class="text-sm">{{ __('No questions for this competition in this matchday.') }}</x-ui.text>
        @endunless
    @else
        {{-- Bonus: po rozstrzygnięciu wynik, wcześniej to, co do zgarnięcia, i ryzyko (ile pytań z odpowiedzią) --}}
        <div class="flex flex-col gap-1 rounded-xl bg-ui-raised/60 px-3 py-2">
            @if ($bonus)
                {{-- Wynik osobno dla ataku i obrony: pudło zeruje tylko swoją stronę --}}
                <div class="flex flex-wrap items-center gap-2 text-sm font-bold">
                    <span>{{ __('Question bonus') }}:</span>
                    @foreach (['attack' => ['swords', 'var(--q-attack)'], 'defense' => ['shield', 'var(--q-defense)']] as $side => [$icon, $color])
                        @if ($bonus[$side.'_missed'])
                            <span class="inline-flex items-center gap-1 rounded-full bg-red-100 px-2 py-0.5 text-red-800 dark:bg-red-500/20 dark:text-red-200"><x-ui.icon :name="$icon" variant="micro" class="size-3.5" /> 0 · {{ __('miss') }}</span>
                        @else
                            <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-white" style="background: {{ $color }}"><x-ui.icon :name="$icon" variant="micro" class="size-3.5" /> +{{ $bonus[$side] }}</span>
                        @endif
                    @endforeach
                </div>
            @else
                <b class="text-sm">{{ $answers->isEmpty() ? __('No questions answered: no bonus, no risk.') : __('Up for grabs: attack +:a, defence +:d', ['a' => $attack, 'd' => $defense]) }}</b>
                <div class="h-1.5 overflow-hidden rounded-full bg-ui-line" role="meter" aria-valuemin="0" aria-valuemax="{{ $questions->count() }}" aria-valuenow="{{ $answers->count() }}" aria-label="{{ __('Risk') }}">
                    <i class="block h-full bg-linear-to-r from-good via-gold to-bad transition-[width] duration-500" style="width: {{ round(100 * $answers->count() / max(1, $questions->count())) }}%"></i>
                </div>
                <small class="text-xs text-ui-muted">{{ __('Click again to take an answer back. A miss in an attack question wipes the attack bonus, a miss in a defence question wipes the defence bonus.') }}</small>
            @endif
        </div>

        {{-- Szybkie odpowiedzi (18.12.2026): jak poprzednio i propozycja podziału na atak i obronę --}}
        @if ($open && ($likeBefore > 0 || $answers->count() > 1))
            <div class="flex flex-wrap gap-1.5">
                @if ($likeBefore > 0)
                    <button type="button" wire:click="answerLikeBefore" wire:loading.attr="disabled" wire:target="answerLikeBefore"
                        class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-ui-line bg-ui-raised px-2.5 text-xs font-semibold transition hover:border-club/50 active:scale-95">
                        <x-ui.icon name="arrow-path" variant="micro" class="size-3.5 text-club" />{{ __('Answer like before') }} <span class="tabular-nums text-ui-muted">({{ $likeBefore }})</span>
                    </button>
                @endif
                @if ($answers->count() > 1)
                    <button type="button" wire:click="suggestSplit" wire:loading.attr="disabled" wire:target="suggestSplit" title="{{ __('Half of your answered questions go to attack and the rest to defence, at random.') }}"
                        class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-ui-line bg-ui-raised px-2.5 text-xs font-semibold transition hover:border-club/50 active:scale-95">
                        <x-ui.icon name="scale" variant="micro" class="size-3.5 text-club" />{{ __('Random split') }}
                    </button>
                @endif
            </div>
        @endif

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
            @endphp
            {{-- Pytanie z odpowiedzią: pasek z lewej w kolorze strony bonusu (miecze = atak, tarcza = obrona) --}}
            @php $sideColor = $mine ? ($mine->side === 'defense' ? 'var(--q-defense)' : 'var(--q-attack)') : null; @endphp
            <div wire:key="q-{{ $active }}-{{ $question->id }}" @if ($sideColor) style="border-inline-start-color: {{ $sideColor }}; background: color-mix(in srgb, {{ $sideColor }} 6%, transparent)" @endif
                @class([
                    'flex flex-col gap-1.5 rounded-lg border border-s-[3px] px-2.5 py-1 transition duration-200 hover:shadow-sm sm:flex-row sm:flex-wrap sm:items-center sm:gap-2',
                    'border-ui-line' => true,
                ])>
                <div class="flex min-w-0 flex-1 items-start gap-1.5 text-[13px]">
                    <span class="w-4 shrink-0 font-semibold tabular-nums text-ui-muted">{{ $loop->iteration }}.</span>
                    <span class="min-w-0 flex-1 font-medium leading-snug">{{ $question->text }}
                        @if ($was = $previous[$question->id] ?? null)
                            {{-- Poprzednia odpowiedź na to samo pytanie z banku --}}
                            <span class="ms-1 inline-flex items-center gap-0.5 whitespace-nowrap rounded-full bg-ui-raised px-1.5 align-middle text-[10px] font-semibold text-ui-muted" title="{{ __('Your answer last time') }}">
                                {{ __('Last time') }}: {{ $was['answer'] ? __('Yes') : __('No') }}
                                <x-ui.icon :name="$was['side'] === 'defense' ? 'shield' : 'swords'" variant="micro" class="size-3" />
                            </span>
                        @endif
                    </span>
                    @if ($result)
                        <x-ui.chip :variant="$result[0]">{{ $result[1] }}</x-ui.chip>
                    @elseif ($question->correct !== null)
                        <x-ui.chip>{{ $question->correct ? __('Yes') : __('No') }}</x-ui.chip>
                    @endif
                </div>
                <div class="flex shrink-0 items-center gap-1 ps-5 sm:ps-0">
                    @foreach (['yes' => __('Yes'), 'no' => __('No')] as $option => $label)
                        <button type="button" wire:click="answerQuestion({{ $question->id }}, '{{ $value === $option ? '' : $option }}')" @disabled(!$open) aria-pressed="{{ $value === $option ? 'true' : 'false' }}"
                            @class([
                                'h-7 min-w-10 rounded-md px-2 text-xs font-bold transition duration-150 active:scale-95 disabled:cursor-default',
                                'bg-club text-club-ink shadow-sm' => $value === $option,
                                'bg-ui-raised hover:bg-ui-raised/70' => $value !== $option,
                            ])>{{ $label }}</button>
                    @endforeach
                    {{-- Strona bonusu: miecze (atak) albo tarcza (obrona), tylko przy pytaniu z odpowiedzią; kolory z panelu --}}
                    <div @class(['ms-auto flex gap-1 transition-opacity duration-200 sm:ms-1.5', 'pointer-events-none opacity-30' => !$mine])>
                        @foreach (['attack' => ['swords', __('Attack'), 'var(--q-attack)'], 'defense' => ['shield', __('Defence'), 'var(--q-defense)']] as $side => [$icon, $label, $color])
                            @php $on = $mine && $mine->side === $side; @endphp
                            <button type="button" wire:click="questionSide({{ $question->id }}, '{{ $side }}')" @disabled(!$open || !$mine) title="{{ $label }}" aria-label="{{ $label }}" aria-pressed="{{ $on ? 'true' : 'false' }}"
                                @if ($on) style="color: {{ $color }}; background: color-mix(in srgb, {{ $color }} 16%, transparent); border-color: color-mix(in srgb, {{ $color }} 45%, transparent)" @endif
                                @class([
                                    'grid size-7 place-items-center rounded-md border transition duration-150 active:scale-90 disabled:cursor-default',
                                    'border-dashed border-ui-line text-ui-muted hover:text-ui-ink' => !$on,
                                ])><x-ui.icon :name="$icon" class="size-4" /></button>
                        @endforeach
                    </div>
                </div>
                @php $fans = $crowd[$question->id] ?? null; @endphp
                @if ($fans && $fans['yes'] !== null)
                    {{-- Jak odpowiadali kibice: zielone TAK, czerwone NIE; „Ty” przy odpowiedzi gracza --}}
                    <div class="w-full basis-full ps-5 pb-0.5 sm:order-last">
                        <div class="flex h-1.5 overflow-hidden rounded-full bg-bad/70" role="img" aria-label="{{ __('Fans') }}: {{ __('Yes') }} {{ $fans['yes'] }}%, {{ __('No') }} {{ 100 - $fans['yes'] }}%">
                            <i class="block h-full bg-good" style="width: {{ $fans['yes'] }}%"></i>
                        </div>
                        <div class="mt-0.5 flex justify-between text-[11px] tabular-nums text-ui-muted">
                            <span @class(['font-bold text-ui-ink' => $value === 'yes'])>{{ __('Yes') }} {{ $fans['yes'] }}%@if ($value === 'yes') · {{ __('You') }}@endif</span>
                            <span>{{ trans_choice(':n answer|:n answers', $fans['answers'], ['n' => $fans['answers']]) }}</span>
                            <span @class(['font-bold text-ui-ink' => $value === 'no'])>@if ($value === 'no'){{ __('You') }} · @endif{{ __('No') }} {{ 100 - $fans['yes'] }}%</span>
                        </div>
                    </div>
                @endif
            </div>
        @endforeach
    @endif
    @if ($friendly && $questions->isNotEmpty())
        </div>
    @endif
</section>
