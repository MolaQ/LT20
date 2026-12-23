{{--
    Zakładki rozgrywek nad kartą składu i pytań (2.4.125, 23.12.2026): wszystkie rozgrywki gracza w jednym rzędzie,
    bez przewijania także na telefonie. Na każdej: nazwa, skład (wystawieni / limit) i pytania (z odpowiedzią / wszystkie),
    braki na bursztynowo, komplet na zielono. Na telefonie pasek przykleja się pod górnym paskiem strony, więc przy
    przewijaniu listy zawodników zawsze widać, do których rozgrywek trafia kliknięty zawodnik.
--}}
@php
    $tabActive = $this->activeQuestionSet();
    $tabStatus = collect($this->setStatus)->keyBy('set');
    $tabCount = count($this->questionSets);
@endphp
<div class="sticky top-[57px] z-20 -mx-3.5 border-b border-ui-line bg-ui-bg/95 px-3.5 py-2 backdrop-blur lg:static lg:mx-0 lg:border-0 lg:bg-transparent lg:p-0 lg:backdrop-blur-none">
    <div class="grid gap-1.5 sm:gap-2" style="grid-template-columns: repeat({{ max(1, $tabCount) }}, minmax(0, 1fr))" role="tablist" aria-label="{{ __('Your competitions') }}">
        @foreach ($this->questionSets as $setValue => $set)
            @php
                $line = $tabStatus->get($setValue);
                $isTab = $setValue === $tabActive;
                $players = count($line['players'] ?? []);
                $max = $line['max'] ?? \App\Support\Designation::value('max_players');
                $friendly = $this->isFriendlySet($setValue);
                $total = $friendly ? 0 : count($line['questions'] ?? []);
                $answered = $line['summary']['answered'] ?? 0;
            @endphp
            <button type="button" role="tab" wire:click="pickSet('{{ $setValue }}')" wire:key="tip-tab-{{ $setValue }}" aria-selected="{{ $isTab ? 'true' : 'false' }}"
                style="{{ $set['style'] }}"
                @class([
                    'comp-chip min-w-0 rounded-xl px-1.5 py-1.5 text-start transition duration-200 sm:px-3 sm:py-2',
                    'shadow-lg ring-2 ring-(--c-accent)/40 ring-offset-0' => $isTab,
                    'opacity-60 hover:-translate-y-0.5 hover:opacity-100' => !$isTab,
                ])>
                <span class="line-clamp-2 flex min-h-[2lh] items-center text-[11.5px] font-extrabold leading-tight sm:line-clamp-1 sm:block sm:min-h-0 sm:truncate sm:text-[13px]">{{ $set['label'] }}</span>
                <span class="mt-1 grid grid-cols-2 gap-0.5 text-[10.5px] font-bold tabular-nums sm:flex sm:gap-3 sm:text-xs">
                    <span @class(['inline-flex items-center justify-center gap-0.5 rounded bg-black/20 py-px sm:justify-start sm:bg-transparent sm:py-0', 'text-amber-300' => $players === 0, 'text-emerald-300' => $players >= $max]) title="{{ __('Squad') }}">
                        <x-ui.icon name="user-group" variant="micro" class="size-3" />{{ $players }}/{{ $max }}
                    </span>
                    @if ($total > 0)
                        <span @class(['inline-flex items-center justify-center gap-0.5 rounded bg-black/20 py-px sm:justify-start sm:bg-transparent sm:py-0', 'text-amber-300' => $answered === 0, 'text-emerald-300' => $answered >= $total]) title="{{ __('Questions') }}">
                            <x-ui.icon name="question-mark-circle" variant="micro" class="size-3" />{{ $answered }}/{{ $total }}
                        </span>
                    @else
                        <span class="inline-flex items-center justify-center rounded bg-black/20 py-px opacity-60 sm:bg-transparent sm:py-0" title="{{ __('Questions are not active in friendlies') }}">–</span>
                    @endif
                </span>
            </button>
        @endforeach
    </div>
</div>
