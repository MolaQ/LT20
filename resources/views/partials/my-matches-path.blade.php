{{--
    „Twoje mecze w Lidze Legend” / „Twoje mecze w Europie”: kolumna na kolejkę (etykieta etapu jako link do kolejki),
    w niej karta każdego meczu zespołu gracza (Liga Legend: dwie). Pasek koloru: zielony = wygrana (awans),
    szary = remis, czerwony = porażka (odpadnięcie), bursztynowy = przed wynikiem. Kliknięcie karty otwiera okno pojedynku.

    Parametry: $title, $status, $rounds (liczba kolejek), $perRound (meczów w kolejce), $path (kolejka => lista meczów),
    $entryId (wpis gracza), $eliminated (kolejka odpadnięcia albo null), $stageLabel (fn(int): string),
    $stageUrl (fn(int): string, link etykiety kolejki) albo $stageAction (metoda komponentu wywoływana z numerem kolejki),
    opcjonalnie $stageExtra (fn(int): string, tekst pod etykietą), $knockout (puchar: „Awans” / „Odpada”), $current (wybrana kolejka),
    $colorKey (barwy rozgrywek grafiki), $competitionName i $teamName (podpisy grafiki).
    07.12.2026: przycisk udostępniania robi grafikę 4:5 z meczami jeden pod drugim (x-matches-graphic).
    Używany na /results (ligi, podwórkowa, Liga Legend, puchary europejskie) i na /tips („Twoje mecze ligowe”).
--}}
<section class="lech-bar-shadow overflow-hidden rounded-2xl border border-lech-950/20 bg-ui-surface dark:border-lech-900">
    <header class="lech-bar flex flex-wrap items-center justify-between gap-2 px-5 py-3">
        <h3 class="flex items-center gap-2 font-bold">
            @if ($pathIcon = \App\Support\HallOfFame::iconUrls()[$colorKey ?? ''] ?? null)
                <img src="{{ $pathIcon }}" alt="{{ __('Trophy') }}" class="size-9 shrink-0 object-contain drop-shadow">
            @else
                <x-ui.icon name="trophy" class="size-5 text-lech-200" />
            @endif
            {{ $title }}
        </h3>
        <span class="flex items-center gap-2">
            <span class="text-sm font-semibold text-lech-200">{{ $status }}</span>
            <x-share-image :title="$title" data-share-for="#my-matches-graphic" class="text-white" />
        </span>
    </header>
    @php
        // Grafika: wiersz na kolejkę do ostatniej, w której jest mecz (albo do odpadnięcia), bez pustego ogona sezonu.
        $graphicRounds = [];
        $ownerTeam = null;
        try {
        $lastStage = max(array_merge([1], array_keys(array_filter($path ?? [], fn ($list) => count($list) > 0))));
        foreach (range(1, max($lastStage, min($rounds, $current ?? 1))) as $stage) {
            $graphicRounds[] = [
                'label' => $stageLabel($stage),
                'matches' => collect($path[$stage] ?? [])->map(function ($fx) use ($entryId, &$ownerTeam) {
                    $home = $fx->home_entry_id === $entryId;
                    // Drużyna gracza do oznaczenia na X (2.4.132, x-matches-graphic owner).
                    $ownerTeam ??= ($home ? $fx->home : $fx->away)?->seasonTeam;
                    $mine = $home ? $fx->home_goals : $fx->away_goals;
                    $theirs = $home ? $fx->away_goals : $fx->home_goals;
                    $rivalTeam = $fx->isBye() ? null : ($home ? $fx->away : $fx->home)?->seasonTeam;
                    $rival = $fx->isBye() ? \App\Models\Fixture::virtualOpponent() : ($rivalTeam?->name ?? __('Opponent not known yet'));

                    return [
                        'rival' => $rival,
                        'rival_team' => $rivalTeam,
                        'score' => $fx->isPlayed() ? $mine . ':' . $theirs : null,
                        'outcome' => match (true) {
                            ! $fx->isPlayed() => null,
                            (bool) $fx->decided_by_time => $fx->winner_entry_id === $entryId ? 'W' : 'L',
                            $mine > $theirs => 'W',
                            $mine === $theirs => 'D',
                            default => 'L',
                        },
                    ];
                })->values()->all(),
            ];
        }
        } catch (\Throwable $e) {
            // Grafika jest dodatkiem: błąd nie może wyłączyć strony z meczami (zapis w logu).
            report($e);
            $graphicRounds = [];
        }
    @endphp
    @if ($graphicRounds !== [])
    <x-matches-graphic id="my-matches-graphic" :title="$competitionName ?? $title" :team="$teamName ?? ''" :status="$status"
        :color-key="$colorKey ?? 'league_1'" :rounds="$graphicRounds" :per-round="$perRound" :owner="$ownerTeam" />
    @endif
    {{-- Pasek przesuwany w bok bez suwaka (palcem albo strzałkami), wybrana kolejka przewinięta na środek --}}
    <x-ui.scroller class="relative p-4" wire:key="path-scroll-{{ $current ?? 0 }}"
        x-init="const c = $el.querySelector('[data-current]'); if (c && $el.scrollWidth > $el.clientWidth) $el.scrollLeft = c.offsetLeft - ($el.clientWidth - c.clientWidth) / 2">
        <ol class="grid gap-2" style="grid-template-columns: repeat({{ $rounds }}, minmax(6.5rem, 1fr));">
            @foreach (range(1, $rounds) as $stage)
                @php
                    $stageFixtures = $path[$stage] ?? [];
                    $gone = $eliminated !== null && $stage > $eliminated;
                @endphp
                <li class="flex flex-col gap-1.5" wire:key="path-{{ $stage }}" @if ($stage === ($current ?? null)) data-current @endif>
                    @php
                        // Etykieta kolejki jako przycisk z ikoną listy (14.12.2026): widać, że otwiera całą kolejkę. Dwie linie, bez ucinania.
                        $stageClass = ($stage === $current ? 'border-lech-600 bg-lech-600 text-white dark:border-lech-500' : 'border-ui-line bg-ui-raised text-ui-muted hover:border-lech-400 hover:text-club')
                            . ' flex min-h-9 items-center justify-center gap-1 rounded-lg border px-1.5 py-1 text-center text-[11px] font-semibold uppercase leading-tight tracking-wide transition';
                        $stageTitle = isset($stageAction) ? __('Show this matchday') : __('All matches of :stage', ['stage' => $stageLabel($stage)]);
                    @endphp
                    @if (isset($stageAction))
                        {{-- /tips: etykieta wybiera kolejkę do typowania (zamiast kafelków kolejek) --}}
                        <button type="button" wire:click="{{ $stageAction }}({{ $stage }})" class="{{ $stageClass }}" title="{{ $stageTitle }}">
                            <x-ui.icon name="list-bullet" variant="micro" class="size-3.5 shrink-0 opacity-70" />
                            <span class="line-clamp-2">{{ $stageLabel($stage) }}</span>
                        </button>
                    @else
                        <a href="{{ $stageUrl($stage) }}" wire:navigate class="{{ $stageClass }}" title="{{ $stageTitle }}">
                            <x-ui.icon name="list-bullet" variant="micro" class="size-3.5 shrink-0 opacity-70" />
                            <span class="line-clamp-2">{{ $stageLabel($stage) }}</span>
                        </a>
                    @endif
                    @if (isset($stageExtra))
                        {{-- Dodatkowa linia pod etykietą, np. mecz Lecha w tej kolejce --}}
                        <span class="truncate text-center text-[11px] text-ui-muted">{{ $stageExtra($stage) }}</span>
                    @endif
                    @foreach (range(0, $perRound - 1) as $slot)
                        @php
                            $fx = $stageFixtures[$slot] ?? null;
                            $isHome = $fx && $fx->home_entry_id === $entryId;
                            $opponent = $fx ? ($isHome ? $fx->away : $fx->home) : null;
                            $opponentName = $fx && $fx->isBye() ? \App\Models\Fixture::virtualOpponent() : $opponent?->seasonTeam->name;
                            $myGoals = $fx ? ($isHome ? $fx->home_goals : $fx->away_goals) : null;
                            $theirGoals = $fx ? ($isHome ? $fx->away_goals : $fx->home_goals) : null;
                            [$strip, $stateClass, $stateText] = match (true) {
                                $fx === null && $gone => ['bg-zinc-400 dark:bg-zinc-600', 'text-ui-muted', __('Team eliminated')],
                                $fx === null => ['bg-ui-line', 'text-zinc-400', '—'],
                                !$fx->isPlayed() => ['bg-amber-400', 'text-amber-700 dark:text-amber-300', __('Not played yet')],
                                // Rzuty karne (puchary): decyduje zwycięzca pary, inaczej bramki (także z wirtualnym rywalem).
                                $fx->decided_by_time => $fx->winner_entry_id === $entryId
                                    ? ['bg-green-500', 'text-green-700 dark:text-green-400', __('Through on penalties')]
                                    : ['bg-red-500', 'text-red-600 dark:text-red-400', __('Out on penalties')],
                                $myGoals > $theirGoals => ['bg-green-500', 'text-green-700 dark:text-green-400', ($knockout ?? false) ? __('Through') : __('Victory')],
                                $myGoals === $theirGoals => ['bg-zinc-400', 'text-ui-muted', __('Tie')],
                                default => ['bg-red-500', 'text-red-600 dark:text-red-400', ($knockout ?? false) ? __('Out') : __('Defeat')],
                            };
                        @endphp
                        @if ($fx)
                            <button type="button" wire:click="$dispatch('show-duel', { id: {{ $fx->id }} })" title="{{ __('Match details') }}"
                                class="{{ $stage === $current ? 'ring-2 ring-lech-600 dark:ring-lech-400' : '' }} {{ \App\Support\Pennant::stakeClass($fx->id) }} relative flex flex-1 flex-col overflow-hidden rounded-xl border border-ui-line bg-ui-surface text-center transition hover:shadow-md">
                                <span class="{{ $strip }} relative block h-1.5 w-full"></span>
                                @if ($opponent?->seasonTeam && !$fx->isBye())
                                    {{-- Herb rywala jako przygaszony znak wodny w rogu kafelka (wariant C, 09.12.2026) --}}
                                    <x-crest :team="$opponent->seasonTeam" :size="80" class="pointer-events-none absolute -bottom-4 -right-3.5 opacity-20" />
                                @endif
                                <span class="relative flex w-full flex-1 flex-col items-center gap-0.5 px-2 py-2">
                                    <span class="text-2xl font-black tabular-nums text-lech-900 dark:text-white">
                                        {{ $fx->isPlayed() ? $myGoals . ':' . $theirGoals : '–' }}
                                    </span>
                                    <span class="w-full truncate text-xs text-ui-muted {{ $opponent?->seasonTeam?->is_bot || ($fx && $fx->isBye()) ? 'italic' : '' }}">{{ $opponentName ?? __('Opponent not known yet') }}</span>
                                    <span class="{{ $stateClass }} text-xs font-semibold">{{ $stateText }}</span>
                                </span>
                            </button>
                        @else
                            <div class="{{ $gone ? 'bg-ui-raised' : 'opacity-60' }} flex flex-1 flex-col overflow-hidden rounded-xl border border-ui-line text-center">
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
    {{-- Podpowiedź (14.12.2026): co otwiera etykieta kolejki, a co kafelek meczu --}}
    <p class="-mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 px-4 pb-3 text-xs text-ui-muted">
        <span class="inline-flex items-center gap-1"><x-ui.icon name="list-bullet" variant="micro" class="size-3.5" />{{ isset($stageAction) ? __('Stage: pick the matchday') : __('Stage: all its matches') }}</span>
        <span class="inline-flex items-center gap-1"><x-ui.icon name="magnifying-glass" variant="micro" class="size-3.5" />{{ __('Score: duel details') }}</span>
    </p>
</section>
