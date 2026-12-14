{{--
    „Twoje sparingi w tym sezonie” (14.12.2026): pasek jak „Twoje mecze w Lidze Legend” (partials/my-matches-path).
    Kolumna na kolejkę: etykieta kolejki (link do sparingów kolejki), pod nią karta każdego sparingu gracza w tej kolejce.
    Pasek koloru: zielony = wygrana, szary = remis, czerwony = porażka, bursztynowy = przed meczem. Klik karty otwiera
    szczegóły sparingu (pages::home.friendly-modal).
    Parametry: $friendlies (przyjęte sparingi gracza w sezonie, z matchday, challenger, opponent, opponentBot), $userId,
    $rounds, $stageUrl (fn(int): string), $current.
--}}
@php
    $byRound = $friendlies->groupBy(fn ($f) => (int) $f->matchday?->number);
    $perRound = max(1, (int) $byRound->map->count()->max());
    $record = ['W' => 0, 'D' => 0, 'L' => 0];
    foreach ($friendlies as $f) {
        if ($score = $f->scoreFor($userId)) {
            $record[$score[0] > $score[1] ? 'W' : ($score[0] < $score[1] ? 'L' : 'D')]++;
        }
    }
@endphp
<section class="lech-bar-shadow overflow-hidden rounded-2xl border border-lech-950/20 bg-ui-surface dark:border-lech-900">
    <header class="lech-bar flex flex-wrap items-center justify-between gap-2 px-5 py-3">
        <h3 class="flex items-center gap-2 font-bold">
            @if ($pathIcon = \App\Support\HallOfFame::iconUrls()[\App\Support\HallOfFame::FRIENDLIES] ?? null)
                <img src="{{ $pathIcon }}" alt="{{ __('Trophy') }}" class="size-9 shrink-0 object-contain drop-shadow">
            @else
                <x-ui.icon name="trophy" class="size-5 text-lech-200" />
            @endif
            {{ __('Your friendlies this season') }}
        </h3>
        <span class="text-sm font-semibold tabular-nums text-lech-200">{{ __('W–D–L') }} {{ $record['W'] }}–{{ $record['D'] }}–{{ $record['L'] }}</span>
    </header>
    <x-ui.scroller class="relative p-4" wire:key="fpath-scroll-{{ $current ?? 0 }}"
        x-init="const c = $el.querySelector('[data-current]'); if (c && $el.scrollWidth > $el.clientWidth) $el.scrollLeft = c.offsetLeft - ($el.clientWidth - c.clientWidth) / 2">
        <ol class="grid gap-2" style="grid-template-columns: repeat({{ $rounds }}, minmax(6.5rem, 1fr));">
            @foreach (range(1, $rounds) as $stage)
                @php
                    $on = $stage === ($current ?? null);
                    $stageClass = ($on ? 'border-lech-600 bg-lech-600 text-white dark:border-lech-500' : 'border-ui-line bg-ui-raised text-ui-muted hover:border-lech-400 hover:text-club')
                        . ' flex min-h-9 items-center justify-center gap-1 rounded-lg border px-1.5 py-1 text-center text-[11px] font-semibold uppercase leading-tight tracking-wide transition';
                    $list = $byRound->get($stage, collect())->values();
                @endphp
                <li class="flex flex-col gap-1.5" wire:key="fpath-{{ $stage }}" @if ($on) data-current @endif>
                    <a href="{{ $stageUrl($stage) }}" wire:navigate class="{{ $stageClass }}" title="{{ __('All matches of :stage', ['stage' => __('Matchday :number', ['number' => $stage])]) }}">
                        <x-ui.icon name="list-bullet" variant="micro" class="size-3.5 shrink-0 opacity-70" />
                        <span class="line-clamp-2">{{ __('Matchday :number', ['number' => $stage]) }}</span>
                    </a>
                    @foreach (range(0, $perRound - 1) as $index)
                        @php
                            $f = $list[$index] ?? null;
                            $score = $f?->scoreFor($userId);
                            $rival = $f?->rivalOf($userId);
                            [$strip, $stateClass, $stateText] = match (true) {
                                $f === null => ['bg-ui-line', 'text-zinc-400', '—'],
                                $score === null => ['bg-amber-400', 'text-amber-700 dark:text-amber-300', __('Not played yet')],
                                $score[0] > $score[1] => ['bg-green-500', 'text-green-700 dark:text-green-400', __('Victory')],
                                $score[0] === $score[1] => ['bg-zinc-400', 'text-ui-muted', __('Tie')],
                                default => ['bg-red-500', 'text-red-600 dark:text-red-400', __('Defeat')],
                            };
                        @endphp
                        @if ($f)
                            <button type="button" wire:click="$dispatch('show-friendly', { id: {{ $f->id }} })" title="{{ __('Match details') }}"
                                class="{{ $on ? 'ring-2 ring-lech-600 dark:ring-lech-400' : '' }} relative flex flex-1 flex-col overflow-hidden rounded-xl border border-ui-line bg-ui-surface text-center transition hover:shadow-md">
                                <span class="{{ $strip }} relative block h-1.5 w-full"></span>
                                @if ($rival)
                                    <x-crest :team="$rival" :size="80" class="pointer-events-none absolute -bottom-4 -right-3.5 opacity-20" />
                                @elseif ($f->opponent_bot_id)
                                    <x-crest :user-id="null" bot :size="80" class="pointer-events-none absolute -bottom-4 -right-3.5 opacity-20" />
                                @endif
                                <span class="relative flex w-full flex-1 flex-col items-center gap-0.5 px-2 py-2">
                                    <span class="text-2xl font-black tabular-nums text-lech-900 dark:text-white">{{ $score ? $score[0] . ':' . $score[1] : '–' }}</span>
                                    <span class="{{ $f->opponent_bot_id && $userId === $f->challenger_id ? 'italic' : '' }} w-full truncate text-xs text-ui-muted">{{ $f->rivalName($userId) }}</span>
                                    <span class="{{ $stateClass }} text-xs font-semibold">{{ $stateText }}</span>
                                </span>
                            </button>
                        @else
                            <div class="flex flex-1 flex-col overflow-hidden rounded-xl border border-ui-line text-center opacity-60">
                                <span class="{{ $strip }} block h-1.5"></span>
                                <span class="flex flex-1 flex-col items-center justify-center gap-0.5 px-2 py-2">
                                    <span class="text-2xl font-black text-zinc-300 dark:text-zinc-600">–</span>
                                    <span class="{{ $stateClass }} text-xs font-semibold">{{ $stateText }}</span>
                                </span>
                            </div>
                        @endif
                    @endforeach
                </li>
            @endforeach
        </ol>
    </x-ui.scroller>
    <p class="-mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 px-4 pb-3 text-xs text-ui-muted">
        <span class="inline-flex items-center gap-1"><x-ui.icon name="list-bullet" variant="micro" class="size-3.5" />{{ __('Stage: all its matches') }}</span>
        <span class="inline-flex items-center gap-1"><x-ui.icon name="magnifying-glass" variant="micro" class="size-3.5" />{{ __('Score: duel details') }}</span>
    </p>
</section>
