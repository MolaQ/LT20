{{--
    Panel „Typy kolejki”: podsumowanie odpowiedzi na pytania (16.12.2026). W każdym zestawie pytania z liczbą odpowiedzi
    TAK i NIE (pasek i procenty), prawidłową odpowiedzią po meczu i unieważnieniem. Filtr: wszyscy albo tylko
    top 10/20/50 najlepiej odpowiadających w sezonie (klasyfikacja Wyroczni, App\Support\Oracle, z progiem odpowiedzi).
    Zmienne: $sets (zestawy z tips-overview), $top. Tokeny motywu (ui-*, good, bad), więc działa w jasnym i ciemnym.
--}}
@php
    $summary = $this->answerSummary;
    $oracleTop = $this->oracleTop;
    $oracleNeed = $oracleTop[0]['need'] ?? null;
@endphp
<x-ui.card id="odpowiedzi" class="space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0 space-y-1">
            <x-ui.heading size="lg">{{ __('Answers to the questions') }}</x-ui.heading>
            <x-ui.text class="text-xs">
                @if ($top > 0)
                    {{ __('Only the answers of the :top best answering players of the season (share of correct answers, at least :need settled answers).', ['top' => $top, 'need' => $oracleNeed ?? \App\Support\Oracle::MIN_ANSWERS]) }}
                @else
                    {{ __('How many players answered YES and how many NO to each question of the matchday.') }}
                @endif
            </x-ui.text>
        </div>
        <x-ui.segmented wire:model.live="top" class="w-full sm:w-80"
            :options="[0 => __('Everyone'), 10 => __('Top :n', ['n' => 10]), 20 => __('Top :n', ['n' => 20]), 50 => __('Top :n', ['n' => 50])]" />
    </div>

    @if ($top > 0 && $oracleTop === [])
        <x-ui.text>{{ __('Nobody has enough settled answers this season yet.') }}</x-ui.text>
    @elseif ($summary === [])
        <x-ui.text>{{ __('No questions in this matchday.') }}</x-ui.text>
    @else
        <div class="grid gap-5 pt-1 lg:grid-cols-2">
            @foreach ($summary as $setKey => $questions)
                <div class="space-y-2.5" wire:key="answers-{{ $setKey }}">
                    <span class="comp-chip inline-flex rounded-lg px-2 py-1 text-[11px] font-bold" style="{{ $sets[$setKey]['style'] ?? '' }}">{{ $sets[$setKey]['label'] ?? $setKey }}</span>
                    <ul class="divide-y divide-ui-line rounded-xl border border-ui-line">
                        @foreach ($questions as $q)
                            @php
                                $all = $q['yes'] + $q['no'];
                                $yesPct = $all > 0 ? (int) round($q['yes'] * 100 / $all) : 0;
                                $noPct = $all > 0 ? 100 - $yesPct : 0;
                                $settled = $q['correct'] !== null && ! $q['voided'];
                            @endphp
                            <li class="space-y-1.5 px-3 py-2.5 transition-colors hover:bg-ui-raised/50">
                                <div class="flex items-start gap-2 text-sm">
                                    <span @class(['min-w-0 flex-1 leading-snug', 'text-ui-muted line-through' => $q['voided']])>{{ $q['text'] }}</span>
                                    @if ($q['voided'])
                                        <span class="shrink-0 rounded-md bg-ui-raised px-2 py-0.5 text-[11px] font-bold text-ui-muted">{{ __('Voided') }}</span>
                                    @elseif ($settled)
                                        <span class="shrink-0 rounded-md bg-ui-raised px-2 py-0.5 text-[11px] font-bold">{{ __('Correct') }}: {{ $q['correct'] ? __('YES') : __('NO') }}</span>
                                    @endif
                                </div>
                                <div class="flex h-2.5 overflow-hidden rounded-full bg-ui-raised" role="img" aria-label="{{ __('YES') }} {{ $yesPct }}%, {{ __('NO') }} {{ $noPct }}%">
                                    @if ($all > 0)
                                        <span class="h-full bg-good transition-all" style="width: {{ $yesPct }}%"></span>
                                        <span class="h-full bg-bad transition-all" style="width: {{ $noPct }}%"></span>
                                    @endif
                                </div>
                                <div class="flex items-center gap-3 text-xs tabular-nums">
                                    <span @class(['font-bold text-good', 'rounded bg-good/15 px-1.5' => $settled && $q['correct'] === true])>
                                        {{ __('YES') }} {{ $q['yes'] }} <span class="font-semibold opacity-75">({{ $yesPct }}%)</span>@if ($settled && $q['correct'] === true) ✓@endif
                                    </span>
                                    <span @class(['font-bold text-bad', 'rounded bg-bad-soft px-1.5' => $settled && $q['correct'] === false])>
                                        {{ __('NO') }} {{ $q['no'] }} <span class="font-semibold opacity-75">({{ $noPct }}%)</span>@if ($settled && $q['correct'] === false) ✓@endif
                                    </span>
                                    <span class="ms-auto text-ui-muted">{{ trans_choice(':count answer|:count answers', $all, ['count' => $all]) }}</span>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </div>
    @endif

    {{-- Lista najlepiej odpowiadających (przy filtrze top) --}}
    @if ($top > 0 && $oracleTop !== [])
        <details class="group rounded-xl border border-ui-line">
            <summary class="flex cursor-pointer list-none items-center justify-between gap-2 rounded-xl px-3 py-2 text-sm font-bold transition-colors hover:bg-ui-raised/60">
                {{ __('Best answering players (:count)', ['count' => count($oracleTop)]) }}
                <x-ui.icon name="chevron-down" variant="micro" class="size-4 text-ui-muted transition group-open:rotate-180" />
            </summary>
            <ol class="divide-y divide-ui-line border-t border-ui-line text-sm">
                @foreach ($oracleTop as $row)
                    <li class="flex items-center gap-3 px-3 py-1.5" wire:key="oracle-{{ $row['team_id'] }}">
                        <span class="w-6 text-right text-xs font-bold tabular-nums text-ui-muted">{{ $row['rank'] }}.</span>
                        <span class="min-w-0 flex-1 truncate font-semibold">{{ $row['name'] }}</span>
                        <span class="text-xs tabular-nums text-ui-muted">{{ $row['hits'] }}/{{ $row['answered'] }}</span>
                        <span class="w-14 text-right font-display font-bold tabular-nums text-club">{{ \App\Support\AwardRace::show(\App\Support\Oracle::KEY, $row['value']) }}%</span>
                    </li>
                @endforeach
            </ol>
        </details>
    @endif
</x-ui.card>
