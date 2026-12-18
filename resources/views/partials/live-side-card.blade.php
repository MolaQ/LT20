{{--
    Jedna strona pojedynku na żywo w układzie okna pojedynku (partials/duel-card): lustrzanie, etykiety przy zewnętrznej
    krawędzi, kafelki przy środku. Kafelek pewny w barwach Lecha, jeszcze otwarty z pulsującą przerywaną ramką, zero
    przygaszone. Atak i obrona po kliknięciu pokazują, skąd są punkty; pytania i zawodnicy jako rząd małych kafelków.
    Parametry: $side, $other (strony z LiveTeam), $left (lewa kolumna), $goals (bramki strony teraz), $live, $ended, $lech ([gole Lecha, rywala]), $shared.
--}}
@php
    $n = $side['numbers'] ?? [];
    $on = $other['numbers'] ?? [];
    $mirror = $left ? '' : 'flex-row-reverse';
    $inner = $left ? 'justify-end' : 'justify-start';
    $label = 'rounded-md bg-ui-raised px-2 py-0.5 text-xs font-medium text-club';
    $sure = 'bg-club text-club-ink shadow-sm';
    $muted = 'bg-lech-100 text-lech-400 dark:bg-lech-900/50 dark:text-lech-500';
    $openTile = 'live-open bg-lech-50 text-club dark:bg-lech-950/40';
    $zero = ['now' => 0, 'min' => 0, 'max' => 0];
    // Suma zakresów (teraz, najmniej, najwięcej).
    $sum = fn (array ...$parts) => ['now' => array_sum(array_column($parts, 'now')), 'min' => array_sum(array_column($parts, 'min')), 'max' => array_sum(array_column($parts, 'max'))];
    $tone = fn (array $r) => match (true) {
        $live && !$ended && $r['min'] !== $r['max'] => $openTile,
        (int) $r['now'] > 0 => $sure,
        default => $muted,
    };
    $tip = $n['tip'] ?? $zero;
    $attack = $sum($n['players'] ?? $zero, $n['qa'] ?? $zero);
    $defense = $sum($n['clean'] ?? $zero, $n['qd'] ?? $zero);
    $rivalDefense = $sum($on['clean'] ?? $zero, $on['qd'] ?? $zero);
    $ownGoals = (int) ($on['own_goals'] ?? 0);
    // Bramki strony teraz (z LiveScore, jak na tablicy).
    $goals = (int) $goals;
    $outlook = ($n['tip_score'] ?? null) ? \App\Support\LiveOdds::tipOutlook([(int) $n['tip_score'][0], (int) $n['tip_score'][1]], [(int) $lech[0], (int) $lech[1]], $ended) : null;
    $tally = fn (string $key) => (int) array_sum(array_column($side['players'], $key));
    $breakdown = [
        'attack' => [[__('Goals of players'), $tally('goals')], [__('Assists'), $tally('assists')], [__('Attack questions'), (int) ($n['qa']['now'] ?? 0)]],
        'defense' => [[__('Clean sheets'), (int) ($n['clean']['now'] ?? 0)], [__('Defence questions'), (int) ($n['qd']['now'] ?? 0)]],
    ];
    $bonuses = [[__('Offensive bonus'), $attack, 'attack'], [__('Defensive bonus'), $defense, 'defense']];
@endphp
<div class="space-y-3 rounded-xl border border-lech-200 bg-lech-50/60 p-3 text-sm dark:border-lech-800 dark:bg-lech-950/40">
    {{-- Nazwa z herbem od strony środka (lewa karta: nazwa, herb; prawa: herb, nazwa) --}}
    <div class="flex min-w-0 items-center gap-2 {{ $inner }}">
        @if ($side['crest'] ?? null)
            <x-crest :spec="$side['crest']" :size="28" :class="$left ? 'order-last' : ''" />
        @endif
        <span class="lech-bar min-w-0 max-w-full truncate rounded-md px-2.5 py-1 font-semibold">{{ $side['name'] }}</span>
    </div>

    {{-- Typ i punkty za typ --}}
    <div class="space-y-1.5">
        <div class="{{ $mirror }} flex items-center justify-between gap-2">
            <span class="{{ $label }}">{{ __('Tip') }}</span>
            <span class="flex h-8 w-16 items-center justify-center rounded-lg font-bold tabular-nums {{ $outlook ? $sure : $muted }}">{{ $outlook ? \App\Support\ScoreLine::format($lechHome ?? true, $n['tip_score'][0], $n['tip_score'][1]) : '—' }}</span>
        </div>
        <div class="{{ $mirror }} flex items-center justify-between gap-2">
            <span class="{{ $label }}">{{ __('Points for the tip') }}</span>
            <span class="flex h-8 w-16 items-center justify-center rounded-lg font-bold tabular-nums {{ $outlook && !$ended && $outlook['now'] !== $outlook['max'] ? $openTile : ($tip['now'] > 0 ? $sure : $muted) }}"
                title="{{ $outlook && !$ended && $outlook['now'] !== $outlook['max'] ? __('Now :now, at most :max by the final whistle.', ['now' => $outlook['now'], 'max' => $outlook['max']]) : '' }}">{{ (int) ($outlook['now'] ?? 0) }}/3</span>
        </div>
    </div>
    @if ($outlook)
        {{-- Składniki typu: pewny, na razie, jeszcze możliwy, już nie --}}
        <div class="grid grid-cols-3 gap-1.5">
            @foreach (['outcome' => __('Outcome'), 'diff' => __('Goal difference'), 'exact' => __('Exact score')] as $part => $what)
                @php
                    $state = $outlook['parts'][$part];
                    [$class, $icon] = match ($state) {
                        'sure' => ['border-lech-600 bg-lech-600 text-white shadow-sm dark:border-lech-500', 'check-circle'],
                        'now' => ['live-dash border-transparent bg-lech-600/80 text-white', 'check-circle'],
                        'possible' => ['live-open border-transparent bg-lech-50 text-club dark:bg-lech-950/40', 'question-mark-circle'],
                        default => ['border-dashed border-lech-200 bg-white/60 text-lech-300 dark:border-lech-800 dark:bg-transparent dark:text-lech-700', 'x-circle'],
                    };
                    $hint = ['sure' => __('certain'), 'now' => __('for now'), 'possible' => __('still possible'), 'lost' => __('no longer possible')][$state];
                @endphp
                <div class="{{ $class }} {{ $part === 'exact' && $state === 'sure' ? 'ui-celebrate' : '' }} flex flex-col items-center gap-0.5 rounded-lg border px-1 py-1.5 text-center" title="{{ $what }}: {{ $hint }}"
                    @if ($part === 'exact' && $state === 'sure' && ($side['user_id'] ?? null) !== null && $side['user_id'] === auth()->id()) data-celebrate="exact-{{ $side['team_id'] }}-{{ implode('-', $n['tip_score']) }}-{{ $lech[0] ?? '' }}-{{ $lech[1] ?? '' }}" @endif>
                    <x-ui.icon :name="$icon" variant="mini" class="size-4" />
                    <span class="w-full truncate text-[11px] font-semibold leading-tight">{{ $what }}</span>
                </div>
            @endforeach
        </div>
    @else
        {{-- Bez typu: puste miejsce tej samej wysokości, żeby wiersze obu drużyn stały na jednej linii --}}
        <div class="invisible grid grid-cols-3 gap-1.5" aria-hidden="true">
            <div class="flex flex-col items-center gap-0.5 rounded-lg border px-1 py-1.5"><x-ui.icon name="x-circle" variant="mini" class="size-4" /><span class="text-[10px] leading-tight">–</span></div>
        </div>
    @endif

    {{-- Bonusy: po kliknięciu, za co są punkty --}}
    <div class="space-y-2 border-t border-lech-200/70 pt-3 dark:border-lech-800">
        @foreach ($bonuses as [$bonusLabel, $range, $key])
            <div class="{{ $mirror }} flex items-center justify-between gap-2">
                <span class="{{ $label }}">{{ $bonusLabel }}</span>
                <span class="relative" x-data="{ o: false }" x-on:click.outside="o = false">
                    <button type="button" x-on:click="o = !o" class="flex h-8 w-16 flex-col items-center justify-center rounded-lg font-bold leading-none tabular-nums {{ $tone($range) }}">
                        {{ $range['now'] }}
                        @if ($live && !$ended && $range['min'] !== $range['max'])
                            <span class="text-[11px] font-semibold opacity-80">{{ __('up to :max', ['max' => $range['max']]) }}</span>
                        @endif
                    </button>
                    <span x-show="o" x-cloak x-transition.opacity class="absolute {{ $left ? 'right-0' : 'left-0' }} top-full z-20 mt-1 w-52 space-y-1 rounded-xl bg-ui-surface p-2.5 text-xs shadow-lg ring-1 ring-ui-line">
                        @foreach ($breakdown[$key] as [$partLabel, $value])
                            <span class="flex justify-between gap-2"><span class="text-ui-muted">{{ $partLabel }}</span><b class="tabular-nums">{{ $value }}</b></span>
                        @endforeach
                    </span>
                </span>
            </div>
        @endforeach
    </div>

    {{-- Skąd bramki: typ + bonus ofensywny (+ samobóje rywala) − obrona rywala = bramki --}}
    @php
        $terms = [[__('Tip'), $tip['now'], 'term'], ['+', null, null], [__('Offensive bonus'), $attack['now'], 'term']];
        if ($ownGoals > 0) {
            $terms[] = ['+', null, null];
            $terms[] = [__('Rival\'s own goals'), $ownGoals, 'term'];
        }
        $terms[] = ['−', null, null];
        $terms[] = [__('Rival\'s defence'), $rivalDefense['now'], 'term'];
        $goalsTerm = [__('Goals'), $goals, 'goals'];
        $terms = $left ? [...$terms, ['=', null, null], $goalsTerm] : [$goalsTerm, ['=', null, null], ...$terms];
    @endphp
    <div class="border-t border-lech-200/70 pt-3 dark:border-lech-800">
        <div class="flex items-start justify-center gap-1">
            @foreach ($terms as $term)
                @if ($term[2] === null)
                    <span class="flex h-8 items-center text-lg font-bold text-lech-400 dark:text-lech-500">{{ $term[0] }}</span>
                @elseif ($term[2] === 'goals')
                    <div class="flex w-12 flex-col items-center gap-1 text-center">
                        <span class="lech-bar flex h-8 w-full items-center justify-center rounded-lg text-base font-black tabular-nums shadow-sm">{{ $term[1] }}</span>
                        <span class="text-[11px] font-bold leading-tight text-club">{{ $term[0] }}</span>
                    </div>
                @else
                    <div class="flex w-12 flex-col items-center gap-1 text-center">
                        <span class="flex h-8 w-full items-center justify-center rounded-lg bg-lech-100 font-bold tabular-nums text-lech-900 ring-1 ring-lech-200 dark:bg-lech-900/60 dark:text-lech-100 dark:ring-lech-800">{{ $term[1] }}</span>
                        <span class="text-[11px] leading-tight text-ui-muted">{{ $term[0] }}</span>
                    </div>
                @endif
            @endforeach
        </div>
    </div>

    {{-- Pytania jak w podglądzie wyników kolejki (x-question-sides i x-question-results): po kliknięciu lista odpowiedzi --}}
    @php
        $qItems = [];
        foreach (['attack', 'defense'] as $sideKey) {
            foreach ($side['questions'][$sideKey] as $q) {
                $qItems[] = [
                    'text' => $q['text'],
                    'answer' => $q['answer'],
                    'side' => $sideKey,
                    'correct' => match ($q['status']) { 'hit' => $q['answer'], 'miss' => !$q['answer'], default => null },
                    'result' => match ($q['status']) { 'open' => 'pending', default => $q['status'] },
                ];
            }
        }
        $qInfo = [
            'items' => $qItems,
            'total' => count($qItems),
            'answered' => count($qItems),
            'attack' => count($side['questions']['attack']),
            'defense' => count($side['questions']['defense']),
            'attack_missed' => collect($side['questions']['attack'])->contains('status', 'miss'),
            'defense_missed' => collect($side['questions']['defense'])->contains('status', 'miss'),
        ];
    @endphp
    @if ($qItems !== [])
        {{-- Rozstrzygnięcie na żywo (18.12.2026): więcej trafionych albo pudeł niż przed odświeżeniem = mignięcie (liveQSet w app.js) --}}
        @php
            $qHits = collect($qItems)->where('result', 'hit')->count();
            $qMisses = collect($qItems)->where('result', 'miss')->count();
        @endphp
        <div x-data="liveQSet" data-key="{{ $side['team_id'] ?? '' }}" data-state="{{ $qHits }}|{{ $qMisses }}" class="rounded-lg"
            @if (($side['user_id'] ?? null) !== null && $side['user_id'] === auth()->id()) data-own="1" @endif>
        <details wire:ignore.self class="group/q border-t border-lech-200/70 pt-2 text-xs dark:border-lech-800">
            <summary class="{{ $mirror }} flex cursor-pointer list-none items-center justify-between gap-2 [&::-webkit-details-marker]:hidden">
                <span class="{{ $label }} inline-flex items-center gap-1">
                    {{ __('Questions') }}
                    <x-ui.icon name="chevron-down" variant="micro" class="size-3 transition group-open/q:rotate-180" />
                </span>
                <x-question-sides :info="$qInfo" @class(['justify-end' => $left]) />
            </summary>
            <x-question-results :info="$qInfo" class="mt-2" />
        </details>
        </div>
    @else
        <div class="{{ $mirror }} flex items-center justify-between gap-2 border-t border-lech-200/70 pt-2 text-xs dark:border-lech-800">
            <span class="{{ $label }}">{{ __('Questions') }}</span>
            <span class="text-ui-muted">{{ $side['bot'] ? __('Bots do not answer questions.') : __('no answers') }}</span>
        </div>
    @endif

    {{-- Zawodnicy jeden pod drugim: pozycja, nazwisko, kafelek z punktami przy środku; wspólni dla obu drużyn na górze,
         w tej samej kolejności, więc stoją na tej samej wysokości. Szczegóły w dymku. --}}
    <div class="space-y-1 border-t border-lech-200/70 pt-2 text-xs dark:border-lech-800">
        <div class="flex {{ $inner }}"><span class="{{ $label }}">{{ __('Fielded players') }}</span></div>
        @php
            $ordered = collect($side['players'])->sortBy(fn ($p) => in_array($p['id'], $shared, true) ? [0, $p['id']] : [1, 0], SORT_REGULAR)->values()->all();
        @endphp
        @forelse ($ordered as $p)
            @php
                $nothing = in_array($p['status'], ['absent', 'resting'], true) || ($ended && $p['status'] === 'bench');
                $points = $p['attack'] + $p['defense'];
                $pClass = match (true) {
                    !$ended && !$nothing && in_array($p['status'], ['played', 'bench', 'unknown'], true) => $openTile,
                    $points > 0 => $sure,
                    default => $muted,
                };
                $short = $p['position'] ? \App\Enums\PlayerPosition::from($p['position'])->short() : '?';
                $info = implode(' · ', array_filter([
                    $p['goals'] ? __('goals: +:n', ['n' => $p['goals']]) : null,
                    $p['assists'] ? __('assists: +:n', ['n' => $p['assists']]) : null,
                    $p['defense'] ? __('clean sheet: +:n', ['n' => $p['defense']]) : null,
                ]));
            @endphp
            <div class="{{ $mirror }} flex h-8 items-center gap-1.5" title="{{ $p['name'] }}{{ $info !== '' ? ': '.$info : '' }}">
                <span class="grid h-6 w-6 shrink-0 place-items-center rounded bg-lech-100 text-[10px] font-bold text-lech-700 dark:bg-lech-900/60 dark:text-lech-200">{{ $short }}</span>
                <span class="min-w-0 flex-1 truncate text-sm {{ $left ? '' : 'text-right' }} {{ $nothing ? 'text-ui-muted' : 'font-medium' }}">{{ $p['name'] }}</span>
                <span class="grid h-7 w-9 shrink-0 place-items-center rounded-md text-sm font-bold tabular-nums {{ $pClass }}">{{ $points }}</span>
            </div>
        @empty
            <p class="text-ui-muted {{ $left ? 'text-right' : '' }}">{{ __('No fielded players.') }}</p>
        @endforelse
    </div>
</div>
