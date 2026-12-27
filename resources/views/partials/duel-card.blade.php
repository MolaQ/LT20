{{--
    Pojedynek dwóch zespołów #LechTYPER (uniwersalne okno pages::home.duel-modal, zdarzenie „show-duel”):
    rozgrywki i runda, tablica wyniku, mecz Lecha z tej kolejki, rozliczenie obu stron i informacja o widoczności na dole.
    Parametry: $card (Rivals::fixture + round + matchday), $competitionName, $roundLabel, $isCup.
    Rozliczenie po wynikach w barwach strony (paleta lech), przed wynikami kafelki x-tone-tile.
--}}
@php
    $phase = $card['phase'];
    [$home, $away] = $card['sides'];
    $phaseBadge = match ($phase) {
        \App\Support\Rivals::OPEN => ['green', __('Tipping open')],
        \App\Support\Rivals::CLOSED => ['amber', __('Tipping closed')],
        default => ['blue', __('Settled')],
    };
    $phaseInfo = match ($phase) {
        \App\Support\Rivals::OPEN => __('Everyone sees whether a tip is in and how many players are fielded. Premium also sees the outcome of the tip and the positions.'),
        \App\Support\Rivals::CLOSED => __('Everyone sees the outcome of the tip and the positions of the fielded players. Premium also sees the exact tip, when it was saved and the players.'),
        default => __('Full settlement: tip, points for the tip and bonuses.'),
    };
    // Etykiety wierszy rozliczenia: jednolite tło.
    $labelClass = 'rounded-md bg-ui-raised px-2 py-0.5 text-xs font-medium text-club';
    // Wartości w rozliczeniu: barwy strony (granat Lecha), zero i brak przygaszone.
    $siteTile = 'inline-flex h-8 items-center justify-center rounded-lg bg-club text-club-ink px-2 font-bold tabular-nums shadow-sm';
    $mutedTile = 'inline-flex h-8 items-center justify-center rounded-lg bg-lech-100 px-2 font-bold tabular-nums text-lech-400 dark:bg-lech-900/50 dark:text-lech-500';
    // Łączne doświadczenie wystawionych zawodników w klubie (po meczu), jedno miejsce po przecinku jak przy rozstrzyganiu remisu.
    $experience = fn (array $side): ?float => $side['score'] ? round((float) $side['score']->experience, 1) : null;
    $formatExp = fn (float $value): string => fmod($value, 1.0) === 0.0 ? (string) (int) $value : number_format($value, 1, ',', '');
    // Rzuty karne (14.12.2026): kto wygrał i czym, doświadczeniem czy wcześniej zapisanym typem.
    $shootout = null;
    if (($card['by_time'] ?? false) && $home['score'] && $away['score']) {
        $winnerSide = $home['winner'] ? $home : $away;
        $loserSide = $home['winner'] ? $away : $home;
        [$winExp, $loseExp] = [$experience($winnerSide), $experience($loserSide)];
        $shootout = $winExp !== $loseExp
            ? __(':team wins on penalties: its fielded players have more experience in the club (:mine against :theirs).', ['team' => $winnerSide['name'], 'mine' => $formatExp((float) $winExp), 'theirs' => $formatExp((float) $loseExp)])
            : __(':team wins on penalties: equal experience (:exp), so the earlier saved tip decides (save no. :mine against :theirs).', [
                'team' => $winnerSide['name'],
                'exp' => $formatExp((float) $winExp),
                'mine' => $winnerSide['score']->tip_order ?? '—',
                'theirs' => $loserSide['score']->tip_order ?? '—',
            ]);
    }
@endphp
<div class="space-y-5" data-share-target>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
            <x-ui.heading size="lg">{{ $competitionName }}</x-ui.heading>
            <x-ui.text size="sm">{{ $roundLabel }}</x-ui.text>
        </div>
        <div class="flex items-center gap-2">
            <x-ui.badge :color="$phaseBadge[0]">{{ $phaseBadge[1] }}</x-ui.badge>
            @if ($phase === \App\Support\Rivals::PLAYED)
                <x-share-image :title="$home['name'].' '.($card['score'] ?? '–').' '.$away['name']" class="text-ui-muted" />
            @endif
        </div>
    </div>

    {{-- Tablica wyników: nazwy zespołów to przyciski do profili --}}
    {{-- Herby i nazwy od góry (items-start): puchary albo dopisek tylko po jednej stronie nie przesuwają drugiej --}}
    {{-- Mecz o Niebieski proporzec (27.12.2026): blada krata w tle, bez podpisu --}}
    <div class="lech-banner {{ \App\Support\Pennant::stakeClass(isset($card['stake_fixture_id']) ? (int) $card['stake_fixture_id'] : null) }} grid grid-cols-[1fr_auto_1fr] items-start gap-3 rounded-xl px-4 py-5">
        @foreach ([$home, null, $away] as $side)
            @if ($side === null)
                <div class="self-center text-center font-display text-2xl font-bold tabular-nums">{{ $card['score'] ?? '–' }}</div>
            @else
                <div class="min-w-0 space-y-1 {{ $loop->first ? 'text-right' : '' }}">
                    @if ($side['crest'] ?? null)
                        <div class="flex px-2.5 {{ $loop->first ? 'justify-end' : '' }}"><x-crest :spec="$side['crest']" :size="44" :user-id="$side['user_id'] ?? null" :bot="(bool) ($side['bot'] ?? false)" /></div>
                    @endif
                    @if ($side['profile'] ?? null)
                        <a href="{{ $side['profile'] }}" wire:navigate
                            class="inline-flex max-w-full truncate rounded-md bg-white/15 px-2.5 py-1 font-semibold text-white ring-1 ring-white/25 transition hover:bg-white/25 {{ $side['bot'] ? 'italic' : '' }}">{{ $side['name'] }}</a>
                    @else
                        <div class="truncate px-2.5 py-1 font-semibold {{ $side['virtual'] || $side['bot'] ? 'italic' : '' }}">{{ $side['name'] }}</div>
                    @endif
                    @if (($side['trophies'] ?? []) !== [])
                        <div class="flex px-2.5 {{ $loop->first ? 'justify-end' : '' }}">
                            <x-champion-trophies :keys="$side['trophies']" :size="20" framed />
                        </div>
                    @endif
                    <div class="truncate px-2.5 text-xs text-white/70">
                        {{ $side['owner'] ?? ($side['bot'] ? __('Bot') : '') }}
                        @if ($side['winner'] && $isCup)
                            &middot; {{ __('goes through') }}
                        @endif
                    </div>
                </div>
            @endif
        @endforeach
    </div>

    {{-- Mecz Lecha z tej kolejki: Lech zawsze po lewej, rywal po prawej, dopisek DOM/WYJAZD --}}
    @if ($lech = $card['matchday'] ?? null)
        @php
            $lechPlayed = $lech->lech_goals !== null && $lech->opponent_goals !== null;
        @endphp
        <div class="rounded-xl border border-lech-200 bg-lech-50/60 px-4 py-3 dark:border-lech-800 dark:bg-lech-950/40">
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-ui-muted">
                <span class="font-semibold uppercase tracking-wide text-club">{{ __('Lech match') }} &middot; {{ __('Matchday :number', ['number' => $lech->number]) }}</span>
                <span class="flex items-center gap-1.5">
                    @if ($lech->competitionLabel())
                        <x-ui.badge size="sm" color="zinc">{{ $lech->competitionLabel() }}</x-ui.badge>
                    @endif
                    @if (filled($lech->opponent))
                        <x-ui.badge size="sm" :color="$lech->is_home ? 'blue' : 'zinc'">{{ $lech->is_home ? __('HOME') : __('AWAY') }}</x-ui.badge>
                    @endif
                </span>
            </div>
            @if (filled($lech->opponent))
                <div class="mt-2 grid grid-cols-[1fr_auto_1fr] items-center gap-3">
                    {{-- Gospodarz po lewej, wynik gospodarz:gość --}}
                    @if ($lech->is_home)
                        <div class="truncate text-right font-bold text-club">{{ config('club.name') }}</div>
                    @else
                        <div class="truncate text-right font-semibold">{{ $lech->opponent }}</div>
                    @endif
                    <div class="rounded-lg bg-ui-surface px-3 py-1 text-center text-2xl font-black tabular-nums text-lech-900 shadow-xs dark:text-white">
                        {{ $lechPlayed ? $lech->scoreLine() : '–:–' }}
                    </div>
                    @if ($lech->is_home)
                        <div class="truncate font-semibold">{{ $lech->opponent }}</div>
                    @else
                        <div class="truncate font-bold text-club">{{ config('club.name') }}</div>
                    @endif
                </div>
            @else
                <div class="mt-2 text-sm text-ui-muted">{{ __('Opponent not set yet.') }}</div>
            @endif
            @if ($lech->kickoff_at)
                <div class="mt-2 text-center text-xs text-ui-muted">
                    {{ $lechPlayed ? __('Played on :date', ['date' => $lech->kickoff_at->translatedFormat('l, j F Y, H:i')]) : __('Kick-off: :date', ['date' => $lech->kickoff_at->translatedFormat('l, j F Y, H:i')]) }}
                </div>
            @endif
            {{-- Protokół prawdziwego meczu w kolumnach (gole, samobóje, kartki, zmiany; puste kolumny pomijamy) --}}
            @if ($lechPlayed && $lech->lech_match_id)
                @php
                    $lechEvents = \App\Models\MatchEvent::with(['player:id,name', 'other:id,name'])->where('lech_match_id', $lech->lech_match_id)->orderBy('id')->get();
                @endphp
                @if ($lechEvents->isNotEmpty())
                    <div class="mt-3 border-t border-lech-200/70 pt-3 dark:border-lech-800">
                        @include('partials.match-protocol-columns', ['events' => $lechEvents])
                    </div>
                @endif
            @endif
        </div>
    @endif

    {{--
        Obie strony w lustrzanym układzie: etykiety przy zewnętrznych krawędziach, kafelki stałej szerokości w jednej
        pionowej linii przy środku okna. Kolor kafelka mówi wszystko (App\Support\Tone), bez znaków +/−.
    --}}
    <div class="grid gap-3 sm:grid-cols-2">
        @foreach ([[$home, $away], [$away, $home]] as [$side, $other])
            @php
                $left = $loop->first;
                $mirror = $left ? '' : 'flex-row-reverse';
                $inner = $left ? 'justify-end' : 'justify-start';
                $tileWidth = 'w-14';
                $bonusSides = [[__('Offensive bonus'), 'offense_bonus'], [__('Defensive bonus'), 'defense_bonus']];
            @endphp
            <div class="space-y-3 rounded-xl border border-lech-200 bg-lech-50/60 p-3 text-sm dark:border-lech-800 dark:bg-lech-950/40" wire:key="side-{{ $loop->index }}">
                {{-- Nazwa z herbem od strony środka okna (lewa karta: nazwa, herb; prawa: herb, nazwa) --}}
                <div class="flex min-w-0 items-center gap-2 {{ $inner }}">
                    @if ($side['crest'] ?? null)
                        <x-crest :spec="$side['crest']" :size="28" :class="$left ? 'order-last' : ''" />
                    @endif
                    @if ($side['profile'] ?? null)
                        <a href="{{ $side['profile'] }}" wire:navigate
                            class="lech-bar min-w-0 max-w-full truncate rounded-md px-2.5 py-1 font-semibold transition hover:opacity-90 {{ $side['bot'] ? 'italic' : '' }}">{{ $side['name'] }}</a>
                    @else
                        <span class="min-w-0 max-w-full truncate rounded-md bg-ui-line px-2.5 py-1 font-semibold text-ui-ink {{ $side['virtual'] || $side['bot'] ? 'italic' : '' }}">{{ $side['name'] }}</span>
                    @endif
                </div>

                @if ($side['virtual'])
                    <x-ui.text size="sm" class="{{ $left ? 'text-right' : '' }}">{{ __('Scores as many as Lech in the real match, minus the player\'s defence.') }}</x-ui.text>
                @elseif ($side['bot'] && !$side['score'])
                    <x-ui.text size="sm" class="{{ $left ? 'text-right' : '' }}">{{ __('Bot: random tip at the kick-off.') }}</x-ui.text>
                @elseif ($side['score'])
                    {{-- ============ Po wynikach: pełne rozliczenie ============ --}}
                    @php
                        $score = $side['score'];
                        $rivalDefense = (int) ($other['score']?->defense_bonus ?? 0);
                        $hits = [[__('Outcome'), $score->outcome_hit], [__('Goal difference'), $score->diff_hit], [__('Exact score'), $score->exact_hit]];
                    @endphp

                    {{-- Typ i punkty za typ: kafelki w barwach strony (granat Lecha), brak typu wyszarzony --}}
                    <dl class="space-y-1.5">
                        <div class="{{ $mirror }} flex items-center justify-between gap-2">
                            <dt class="{{ $labelClass }}">{{ __('Tip') }}</dt>
                            <dd class="{{ $tileWidth }} {{ $score->has_tip ? $siteTile : $mutedTile }}">{{ $score->has_tip ? ($side['tip'] ?? '—') : '—' }}</dd>
                        </div>
                        <div class="{{ $mirror }} flex items-center justify-between gap-2">
                            <dt class="{{ $labelClass }}">{{ __('Points for the tip') }}</dt>
                            <dd class="{{ $tileWidth }} {{ $score->tip_points > 0 ? $siteTile : $mutedTile }}">{{ $score->tip_points }}/3</dd>
                        </div>
                    </dl>

                    {{-- Za co były punkty w typie (regulamin: po 1 pkt): trzy wskaźniki z ikoną, trafiony wypełniony, chybiony przygaszony --}}
                    <div class="grid grid-cols-3 gap-1.5">
                        @foreach ($hits as [$hitLabel, $hit])
                            <div class="{{ $hit ? 'border-lech-600 bg-lech-600 text-white shadow-sm dark:border-lech-500 dark:bg-lech-600' : 'border-dashed border-lech-200 bg-white/60 text-lech-300 dark:border-lech-800 dark:bg-transparent dark:text-lech-700' }} flex flex-col items-center gap-0.5 rounded-lg border px-1 py-1.5 text-center">
                                <x-ui.icon :name="$hit ? 'check-circle' : 'x-circle'" variant="mini" class="size-4" />
                                <span class="w-full truncate text-[11px] font-semibold leading-tight">{{ $hitLabel }}</span>
                            </div>
                        @endforeach
                    </div>

                    {{-- Bonusy ataku i obrony (premium): kafelek z punktami --}}
                    @if ($card['premium'])
                        <div class="space-y-2 border-t border-lech-200/70 pt-3 dark:border-lech-800">
                            @foreach ($bonusSides as [$bonusLabel, $bonusField])
                                <div class="{{ $mirror }} flex items-center justify-between gap-2">
                                    <span class="{{ $labelClass }}">{{ $bonusLabel }}</span>
                                    <span class="{{ $tileWidth }} {{ (int) $score->{$bonusField} > 0 ? $siteTile : $mutedTile }}">{{ $score->{$bonusField} }}</span>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    {{--
                        Skąd wzięły się bramki (regulamin: max(0, typ + bonus ofensywny − bonus defensywny rywala)).
                        Lewa strona: Typ + Bonus − Obrona = Bramki, prawa: Bramki = Typ + Bonus − Obrona, więc bramki stoją przy środku.
                        Składniki w jasnym odcieniu Lecha, bramki w gradiencie banera (lech-bar).
                    --}}
                    @php
                        $terms = [[__('Tip'), $score->tip_points, 'term'], ['+', null, null], [__('Offensive bonus'), $score->offense_bonus, 'term']];
                        // Samobóje wystawionych zawodników rywala to punkty ataku tej strony (R8).
                        if ((int) ($other['score']?->own_goals ?? 0) > 0) {
                            $terms[] = ['+', null, null];
                            $terms[] = [__('Rival\'s own goals'), $other['score']->own_goals, 'term'];
                        }
                        if (!$other['virtual']) {
                            $terms[] = ['−', null, null];
                            $terms[] = [__('Rival\'s defence'), $rivalDefense, 'term'];
                        }
                        $goalsTerm = [__('Goals'), $side['goals'], 'goals'];
                        $terms = $left ? [...$terms, ['=', null, null], $goalsTerm] : [$goalsTerm, ['=', null, null], ...$terms];
                    @endphp
                    <div class="border-t border-lech-200/70 pt-3 dark:border-lech-800">
                        <div class="flex items-start justify-center gap-1">
                            @foreach ($terms as $term)
                                @if ($term[2] === null)
                                    <span class="flex h-8 items-center text-lg font-bold text-lech-400 dark:text-lech-500">{{ $term[0] }}</span>
                                @elseif ($term[2] === 'goals')
                                    <div class="flex w-12 flex-col items-center gap-1 text-center">
                                        <span class="lech-bar flex h-8 w-full items-center justify-center rounded-lg text-base font-black tabular-nums shadow-sm">{{ $term[1] ?? '—' }}</span>
                                        <span class="text-[11px] font-bold leading-tight text-club">{{ $term[0] }}</span>
                                    </div>
                                @else
                                    <div class="flex w-12 flex-col items-center gap-1 text-center">
                                        <span class="flex h-8 w-full items-center justify-center rounded-lg bg-lech-100 font-bold tabular-nums text-lech-900 ring-1 ring-lech-200 dark:bg-lech-900/60 dark:text-lech-100 dark:ring-lech-800">{{ $term[1] ?? '—' }}</span>
                                        <span class="text-[11px] leading-tight text-ui-muted">{{ $term[0] }}</span>
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    </div>

                    @if ($side['tipped_at'] && $isCup)
                        <div class="{{ $mirror }} flex items-center justify-between gap-2 border-t border-lech-200/70 pt-2 text-xs dark:border-lech-800">
                            <span class="{{ $labelClass }}">{{ __('Tip saved') }}</span>
                            {{-- Remis w meczu pucharowym rozstrzyga kolejność zapisu typu (numer), nie same milisekundy --}}
                            <span class="tabular-nums text-ui-muted">
                                {{ $side['tipped_at']->translatedFormat('j M, H:i:s') }}@if ($side['tip_order']) · {{ __('save no. :number', ['number' => $side['tip_order']]) }}@endif
                            </span>
                        </div>
                    @endif
                @else
                    {{--
                        ============ Przed wynikami ============
                        Typ: otwarte bez premium = czy typował; otwarte premium i zamknięte bez premium = rozstrzygnięcie
                        (Lech / Remis / rywal); zamknięte premium = dokładny typ i czas zapisu. „−” = brak typu.
                    --}}
                    <dl class="space-y-1.5">
                        <div class="{{ $mirror }} flex items-center justify-between gap-2">
                            <dt class="{{ $labelClass }}">{{ __('Tip') }}</dt>
                            <dd>
                                @if ($side['tip'])
                                    <x-tone-tile tone="neutral" class="{{ $tileWidth }}">{{ $side['tip'] }}</x-tone-tile>
                                @elseif ($side['outcome'])
                                    <x-tone-tile tone="neutral" class="min-w-14 max-w-40 truncate">{{ $side['outcome'] }}</x-tone-tile>
                                @elseif ($side['tipped'])
                                    <x-tone-tile tone="neutral" class="min-w-14 text-xs">{{ __('Tipped') }}</x-tone-tile>
                                @else
                                    <x-tone-tile tone="zinc" class="{{ $tileWidth }}">−</x-tone-tile>
                                @endif
                            </dd>
                        </div>
                        @if ($side['tip'] && $side['tipped_at'])
                            <div class="{{ $mirror }} flex items-center justify-between gap-2 text-xs">
                                <dt class="{{ $labelClass }}">{{ __('Tip saved') }}</dt>
                                <dd class="tabular-nums text-ui-muted">{{ $side['tipped_at']->translatedFormat('j M, H:i:s') }}</dd>
                            </div>
                        @endif
                    </dl>
                @endif

                {{-- Pytania kolejki: ile z odpowiedzią (premium i po wynikach: ile ataków i obron), Rivals::questions --}}
                @if (isset($side['questions']['items']))
                    {{-- Po wynikach: rozwijana lista odpowiedzi gracza, co weszło, a co wyzerowało bonus --}}
                    <details class="group border-t border-lech-200/70 pt-2 text-xs dark:border-lech-800">
                        <summary class="{{ $mirror }} flex cursor-pointer list-none items-center justify-between gap-2 [&::-webkit-details-marker]:hidden">
                            <span class="{{ $labelClass }} inline-flex items-center gap-1">
                                {{ __('Questions') }}
                                <x-ui.icon name="chevron-down" variant="micro" class="size-3 transition group-open:rotate-180" />
                            </span>
                            <x-question-sides :info="$side['questions']" @class(['justify-end' => $left]) />
                        </summary>
                        <x-question-results :info="$side['questions']" class="mt-2" />
                    </details>
                @elseif ($side['questions'] ?? null)
                    <div class="{{ $mirror }} flex items-center justify-between gap-2 border-t border-lech-200/70 pt-2 text-xs dark:border-lech-800">
                        <span class="{{ $labelClass }}">{{ __('Questions') }}</span>
                        <x-question-sides :info="$side['questions']" @class(['justify-end' => $left]) />
                    </div>
                @endif

                {{--
                    Wystawieni zawodnicy (desygnowanie): przed gwizdkiem liczba (premium: pozycje),
                    po gwizdku pozycje B O P N (premium: nazwiska), Rivals::lineup.
                --}}
                {{-- Łączne doświadczenie wystawionych zawodników (14.12.2026): rozstrzyga remis w pucharze --}}
                @if (($side['score'] ?? null) && ! $side['virtual'])
                    <div class="{{ $mirror }} flex items-center justify-between gap-2 border-t border-lech-200/70 pt-2 text-xs dark:border-lech-800">
                        <span class="{{ $labelClass }}">{{ __('Total experience') }}</span>
                        <span class="{{ $tileWidth }} {{ $experience($side) > 0 ? $siteTile : $mutedTile }}">{{ $formatExp((float) $experience($side)) }}</span>
                    </div>
                @endif

                @if ($side['lineup'] ?? null)
                    @php
                        $lineup = $side['lineup'];
                    @endphp
                    <div class="space-y-1 border-t border-lech-200/70 pt-2 text-xs dark:border-lech-800">
                        <div class="{{ $mirror }} flex items-center justify-between gap-2">
                            <span class="{{ $labelClass }}">{{ __('Fielded players') }}</span>
                            @if (!$lineup['names'] && $lineup['positions'])
                                <span class="flex gap-1">
                                    @foreach ($lineup['positions'] as $short => $onPos)
                                        <span class="{{ $onPos > 0 ? 'bg-lech-100 text-lech-900 ring-1 ring-lech-200 dark:bg-lech-900/60 dark:text-lech-100 dark:ring-lech-800' : 'bg-zinc-100 text-zinc-400 dark:bg-white/5' }} rounded px-1.5 py-0.5 font-bold tabular-nums">{{ $short }} {{ $onPos }}</span>
                                    @endforeach
                                </span>
                            @elseif (!$lineup['names'])
                                <x-tone-tile :tone="$lineup['count'] > 0 ? 'neutral' : 'zinc'" class="{{ $tileWidth }}">{{ $lineup['count'] }}</x-tone-tile>
                            @endif
                        </div>
                        {{-- Zawodnicy jeden pod drugim jak na stronie „Na żywo” (partials/live-side-card): pozycja, nazwisko, punkty
                             przy środku; wspólni dla obu drużyn na górze, więc stoją na tej samej wysokości. --}}
                        @if ($lineup['names'])
                            @php
                                $sharedIds = array_intersect(array_column($side['lineup']['names'] ?? [], 'id'), array_column($other['lineup']['names'] ?? [], 'id'));
                                $orderedNames = collect($lineup['names'])->sortBy(fn ($p) => in_array($p['id'], $sharedIds, true) ? [0, $p['id']] : [1, 0], SORT_REGULAR)->values()->all();
                            @endphp
                            @foreach ($orderedNames as $lineupName)
                                @php
                                    $playerPoints = $lineupName['points'] ?? null;
                                @endphp
                                <div class="{{ $mirror }} flex h-8 items-center gap-1.5">
                                    <span class="grid h-6 w-6 shrink-0 place-items-center rounded bg-lech-100 text-[10px] font-bold text-lech-700 dark:bg-lech-900/60 dark:text-lech-200">{{ $lineupName['position'] !== '' ? $lineupName['position'] : '?' }}</span>
                                    <span class="min-w-0 flex-1 truncate text-sm font-medium {{ $left ? '' : 'text-right' }}">{{ $lineupName['name'] }}</span>
                                    @if ($playerPoints !== null)
                                        <span class="grid h-7 w-9 shrink-0 place-items-center rounded-md text-sm font-bold tabular-nums {{ $playerPoints > 0 ? 'bg-club text-club-ink shadow-sm' : 'bg-lech-100 text-lech-400 dark:bg-lech-900/50 dark:text-lech-500' }}">{{ $playerPoints }}</span>
                                    @endif
                                </div>
                            @endforeach
                        @endif
                    </div>
                @endif
            </div>
        @endforeach
    </div>

    {{-- Przed gwizdkiem: szanse na zwycięstwo (App\Support\PreMatch) --}}
    @if (!empty($card['pre_match']))
        @include('partials.pre-match-panel', ['panel' => $card['pre_match']])
    @endif

    @if (!$card['premium'] && $phase !== \App\Support\Rivals::PLAYED)
        <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-purple-50 px-3 py-2 text-sm dark:bg-purple-500/10">
            <span class="flex items-center gap-2"><x-premium-badge /> {{ __('Premium shows the rival\'s tip before the results.') }}</span>
            <a href="{{ route('support') }}" wire:navigate class="font-semibold text-club underline-offset-2 hover:underline">{{ __('From 5 zł a week') }}</a>
        </div>
    @endif

    {{-- Rzuty karne: kto i dlaczego wygrał (doświadczenie albo kolejność zapisu typu) --}}
    @if ($shootout)
        <div class="flex items-start gap-2 rounded-lg border border-lech-200 bg-lech-50/60 px-3 py-2 text-sm dark:border-lech-800 dark:bg-lech-950/40">
            <x-ui.icon name="trophy" variant="mini" class="mt-0.5 size-4 shrink-0 text-club" />
            <span>{{ $shootout }}</span>
        </div>
    @endif

    {{-- Szczegóły widoczności rozliczenia: na samym dole, kursywą --}}
    <p class="text-xs italic text-ui-muted">{{ $phaseInfo }}</p>
</div>
