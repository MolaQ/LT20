{{--
    Wyniki zespołu we wszystkich rozgrywkach sezonu (PlayerStats::competitions), wspólne dla Typuj → Rozgrywki
    i zakładki Wyniki w profilu drużyny (16.12.2026). Zmienne: $competitions, $teamName, opcjonalnie $teamUser (oznaczenie na X).
--}}
@php
    $trophyIcons = \App\Support\HallOfFame::iconUrls();
    // 07.12.2026: kolory meczów jak na /results (pasek u góry: zielony wygrana, szary remis, czerwony porażka,
    // bursztynowy przed meczem), a nie według punktów za typ (czerwone tło przy 0 pkt wyglądało jak przegrana).
    $stripClasses = ['W' => 'bg-green-500', 'D' => 'bg-zinc-400', 'L' => 'bg-red-500'];
    // Forma w nagłówku: zielona W (wygrana), szara R (remis, jak na /results), czerwona P (porażka).
    $formClasses = ['W' => 'bg-green-100 text-green-800 dark:bg-green-500/20 dark:text-green-200', 'D' => 'bg-zinc-300 text-zinc-800 dark:bg-zinc-600 dark:text-zinc-100', 'L' => 'bg-red-600 text-white'];
    $formLetters = ['W' => 'W', 'D' => 'R', 'L' => 'P'];
@endphp

{{--
    Kafelki meczów: kolumna na kolejkę (9 w rzędzie na dużym ekranie, po 3 na mniejszych), w Lidze Legend dwa mecze
    jedna pod drugim. Kolejki bez meczu: szare „odpadł” po odpadnięciu, inaczej puste miejsce na przyszły mecz.
    Puchar Polski na końcu listy. Nagłówek w barwach rozgrywek; przycisk udostępniania robi grafikę 4:5
    z meczami jeden pod drugim (x-matches-graphic, Liga Legend: dwa mecze w wierszu).
--}}
@forelse (collect($competitions)->sortBy(fn ($row) => $row['type'] === \App\Enums\CompetitionType::Cup ? 1 : 0)->values() as $row)
    @php
        $perRound = $row['type'] === \App\Enums\CompetitionType::Legends ? 2 : 1;
        $byRound = collect($row['matches'])->groupBy('round');
    @endphp
    @php
        $graphicId = 'comp-graphic-' . $loop->index;
        $lastRound = max(1, (int) $byRound->keys()->max(), (int) ($row['eliminated_round'] ?? 0));
        $graphicRounds = collect(range(1, min(\App\Models\Matchday::PER_SEASON, $lastRound)))->map(fn ($round) => [
            'label' => $row['type']->stageLabel($round),
            'matches' => $byRound->get($round, collect())->values()->map(fn ($m) => ['rival' => $m['rival'], 'score' => $m['score'], 'outcome' => $m['outcome'], 'rival_team' => $m['rival_team'] ?? null])->all(),
        ])->all();
    @endphp
    <x-matches-graphic :id="$graphicId" :title="$row['name']" :team="$teamName" :status="$row['status']"
        :color-key="$row['trophy']" :rounds="$graphicRounds" :per-round="$perRound" :owner="$teamUser ?? null" />
    <section class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm" wire:key="comp-{{ $loop->index }}">
        <div class="flex flex-wrap items-center gap-3 px-4 py-3"
            style="{{ \App\Support\CompetitionColors::style($row['trophy']) }} background-image: repeating-linear-gradient(115deg, rgb(255 255 255 / 0.05) 0 14px, transparent 14px 28px), linear-gradient(140deg, var(--c-bg1), var(--c-bg2)); color: var(--c-ink); box-shadow: inset 0 -2px 0 var(--c-accent);">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-ui-surface shadow-xs">
                @if (isset($trophyIcons[$row['trophy']]))
                    <img loading="lazy" decoding="async" src="{{ $trophyIcons[$row['trophy']] }}" alt="{{ __('Trophy to win') }}" class="size-7 object-contain" title="{{ __('Trophy to win') }}">
                @else
                    <x-ui.icon name="trophy" class="text-amber-500" />
                @endif
            </span>
            <div class="min-w-0 flex-1">
                <div class="truncate font-semibold">{{ $row['name'] }}</div>
                <div class="text-xs opacity-80">{{ $row['status'] }}</div>
            </div>
            @if ($row['points'] !== null)
                <div class="text-right">
                    <div class="text-xl font-bold tabular-nums">{{ __(':points pts', ['points' => $row['points']]) }}</div>
                    {{-- Forma: plakietka na każdy rozegrany mecz w kolejności kolejek (W wygrana, R remis, P porażka) --}}
                    <div class="mt-1 flex flex-wrap justify-end gap-1">
                        @foreach ($row['matches'] as $formMatch)
                            @if ($formMatch['outcome'])
                                <span class="{{ $formClasses[$formMatch['outcome']] }} flex size-5 items-center justify-center rounded text-[11px] font-black"
                                    title="{{ $row['type']->stageLabel($formMatch['round']) }}: {{ $formMatch['score'] }}">{{ $formLetters[$formMatch['outcome']] }}</span>
                            @endif
                        @endforeach
                    </div>
                </div>
            @endif
            <x-share-image :title="$row['name']" data-share-for="#{{ $graphicId }}" />
        </div>

        <div class="grid grid-cols-3 gap-2 p-3 lg:grid-cols-9">
            @foreach (range(1, \App\Models\Matchday::PER_SEASON) as $round)
                @php
                    $roundMatches = $byRound->get($round, collect())->values();
                    $gone = $row['eliminated_round'] && $round > $row['eliminated_round'];
                @endphp
                <div class="flex min-w-0 flex-col gap-1.5" wire:key="cr-{{ $loop->parent->index }}-{{ $round }}">
                    <div class="truncate text-center text-[11px] font-semibold uppercase tracking-wide text-ui-muted" title="{{ $row['type']->stageLabel($round) }}">{{ $row['type']->stageLabel($round) }}</div>
                    @foreach (range(0, $perRound - 1) as $slot)
                        @php
                            $match = $roundMatches[$slot] ?? null;
                        @endphp
                        @if ($match)
                            {{-- Kliknięcie otwiera uniwersalne okno pojedynku (pages::home.duel-modal) --}}
                            <button type="button" wire:click="$dispatch('show-duel', { id: {{ $match['fixture_id'] }} })" title="{{ __('Match details') }}"
                                class="{{ \App\Support\Pennant::stakeClass((int) $match['fixture_id']) }} relative flex min-w-0 flex-1 flex-col overflow-hidden rounded-xl border border-ui-line bg-ui-surface text-center text-sm transition hover:shadow-md">
                                @if (! empty($match['rival_team']))
                                    <x-crest :team="$match['rival_team']" :size="56" class="pointer-events-none absolute -bottom-3 -right-2.5 opacity-15" />
                                @endif
                                <span class="{{ $match['outcome'] ? $stripClasses[$match['outcome']] : ($match['score'] === null ? 'bg-amber-400' : 'bg-ui-line') }} block h-1.5 w-full"></span>
                                <span class="relative flex w-full flex-1 flex-col items-center gap-0.5 px-1.5 py-2">
                                    <span class="w-full truncate text-xs font-medium">{{ $match['rival'] }}</span>
                                    <span class="flex items-center gap-1">
                                        @if ($match['outcome'])
                                            <span class="{{ $formClasses[$match['outcome']] }} flex size-5 items-center justify-center rounded text-[10px] font-black">{{ $formLetters[$match['outcome']] }}</span>
                                        @endif
                                        <span class="font-bold tabular-nums">{{ $match['score'] ?? '–:–' }}</span>
                                    </span>
                                    @if ($match['tip_points'] !== null)
                                        <span class="text-[11px] text-ui-muted">{{ __('Tip: :points pts', ['points' => $match['tip_points']]) }}</span>
                                    @endif
                                </span>
                            </button>
                        @elseif ($gone)
                            {{-- Zespół już odpadł z rozgrywek (puchary, Liga Legend) --}}
                            <div class="flex flex-1 flex-col items-center justify-center gap-0.5 rounded-xl border border-zinc-400 bg-ui-raised px-1.5 py-2 text-center text-ui-muted dark:border-zinc-600">
                                <x-ui.icon name="x-circle" variant="micro" />
                                <span class="w-full truncate text-[11px] font-medium">{{ __('Team eliminated') }}</span>
                            </div>
                        @else
                            {{-- Mecz jeszcze nieznany (przyszła kolejka albo runda) --}}
                            <div class="flex flex-1 items-center justify-center rounded-xl border border-dashed border-zinc-300 px-1.5 py-2 text-zinc-300 dark:border-zinc-700 dark:text-zinc-600">
                                <span class="font-bold">–:–</span>
                            </div>
                        @endif
                    @endforeach
                </div>
            @endforeach
        </div>
    </section>
@empty
    <x-ui.card>
        <x-ui.text>{{ __('No competitions yet.') }}</x-ui.text>
    </x-ui.card>
@endforelse
<a href="{{ route('results') }}" wire:navigate class="text-sm font-semibold text-club underline-offset-2 hover:underline">{{ __('Results and tables') }}</a>
