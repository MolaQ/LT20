{{--
    Sezon w liczbach (PremiumStats::wrap, 09.12.2026; nowy wygląd 16.12.2026): po lewej duży kafel punktów z podziałem
    na punkty za typy i bonusowe, po prawej kafle z ikonami (miejsce w lidze, najlepsza kolejka, celność z paskiem,
    dokładne wyniki, ulubiony typ, najwyższe zwycięstwo). Kolory z tokenów motywu, więc jasny i ciemny wyglądają tak samo
    dobrze. Przycisk udostępnienia robi z całości grafikę.
    Parametry: wrap (wynik PremiumStats::wrap), team (User do herbu), seasonTitle, title (nagłówek).
    Używane w „Moje statystyki” (Twój sezon w liczbach) i na profilu drużyny (Sezon w liczbach, dla każdego).
    Podsumowanie sezonu (2.4.122): pod kafelkami pas z trofeami zdobytymi w sezonie (ikony z gabloty) i wynikiem
    w pucharach, więc po zakończonym sezonie grafika z przycisku udostępnienia ma miejsce, najlepszą kolejkę i trofea.
    Opcjonalnie post: tekst posta przy udostępnianiu.
    „Twój sezon” (25.12.2026): pas z najlepszym typem sezonu, ulubionym zawodnikiem i porównaniem z innymi graczami,
    na dole gotowe grafiki z serwera (X poziomo, post 4:5, relacja 9:16, OgImageController::season) i link do
    podsumowania na profilu klubu z kartą w podglądzie. Parametr season (Season) do grafik i linku.
    Telefon: podpisy kafelków łamią się na dwa wiersze zamiast ucinać. Animacje: liczba punktów odlicza w górę, paski
    odsłaniają się od lewej, kafelki wjeżdżają po kolei, trofea wskakują (bez ruchu przy „ogranicz ruch”).
--}}
@php
    $wrapTrophies = $wrap['trophies'] ?? [];
    $wrapCups = $wrap['cups'] ?? [];
    $wrapIcons = $wrapTrophies !== [] || $wrapCups !== [] ? \App\Support\HallOfFame::iconUrls() : [];
    $wrapTotal = max(1, $wrap['tip_points'] + $wrap['bonus']);
    $wrapTiles = array_values(array_filter([
        $wrap['league'] ? ['trophy', __('place in the league'), $wrap['league']['place'] . '.', $wrap['league']['name'] . ' · ' . __('of :count teams', ['count' => $wrap['league']['of']]), null, 'text-gold bg-gold/15 ring-gold/25'] : null,
        $wrap['best'] ? ['star', __('best matchday'), $wrap['best']['points'] . ' ' . __('pts'), __('Matchday :number', ['number' => $wrap['best']['number']]), null, 'text-club bg-club/10 ring-club/20'] : null,
        ['check-circle', __('correct outcomes'), $wrap['outcome'] . '%', trans_choice(':count matchday played|:count matchdays played', $wrap['played'], ['count' => $wrap['played']]), (int) $wrap['outcome'], 'text-good bg-good/15 ring-good/25'],
        ['bolt', __('exact scores'), $wrap['exact'], __('bullseyes in the season'), null, 'text-gold bg-gold/15 ring-gold/25'],
        $wrap['favourite'] ? ['heart', __('favourite tip'), config('club.short_name') . ' ' . $wrap['favourite'][0] . ':' . $wrap['favourite'][1], trans_choice(':count time|:count times', $wrap['favourite'][2], ['count' => $wrap['favourite'][2]]), null, 'text-bad bg-bad/10 ring-bad/20'] : null,
        $wrap['win'] ? ['fire', __('biggest win'), $wrap['win']['score'], $wrap['win']['rival'] . ' · ' . $wrap['win']['competition'], null, 'text-club bg-club/10 ring-club/20'] : null,
    ]));
@endphp
<section data-share-target class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm">
    <div class="comp-banner flex items-center justify-between gap-3 !rounded-none !border-x-0 !border-t-0 px-5 py-4 !shadow-none" style="{{ \App\Support\CompetitionColors::style('league_1') }}">
        <div class="relative flex min-w-0 items-center gap-3">
            <x-crest :team="$team" :size="40" class="drop-shadow" />
            <div class="min-w-0">
                <p class="text-[11px] font-bold uppercase tracking-widest opacity-80">{{ $seasonTitle }}</p>
                <h2 class="font-display text-lg font-bold leading-tight sm:text-2xl">{{ $title }}</h2>
            </div>
        </div>
        <div class="relative"><x-share-image free invite :title="$title" :post="$post ?? null" /></div>
    </div>

    <div class="grid gap-3 p-3 sm:p-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,2.2fr)]">
        {{-- Punkty w sezonie: duża liczba i podział typy / bonusy --}}
        <div class="relative flex flex-col justify-between gap-4 overflow-hidden rounded-2xl bg-club p-5 text-club-ink">
            <div class="ui-stripes pointer-events-none absolute inset-0 opacity-40"></div>
            <div class="relative">
                <p class="text-xs font-bold uppercase tracking-widest opacity-80">{{ __('points in the season') }}</p>
                <p class="ui-num mt-1 font-display text-6xl font-black leading-none tabular-nums" x-data="uiCountUp({{ (int) $wrap['points'] }})">{{ $wrap['points'] }}</p>
            </div>
            <div class="relative space-y-2">
                <div class="flex h-2.5 overflow-hidden rounded-full bg-black/20">
                    <div class="ui-reveal h-full bg-white/90" style="width: {{ round($wrap['tip_points'] / $wrapTotal * 100) }}%"></div>
                    <div class="ui-reveal h-full bg-amber-300" style="--i: 1; width: {{ round($wrap['bonus'] / $wrapTotal * 100) }}%"></div>
                </div>
                <div class="flex flex-wrap gap-x-4 gap-y-1 text-xs font-semibold">
                    <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-white/90"></span>{{ $wrap['tip_points'] }} {{ __('tip points') }}</span>
                    <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-amber-300"></span>{{ $wrap['bonus'] }} {{ __('bonus points') }}</span>
                </div>
            </div>
        </div>

        {{-- Pozostałe liczby sezonu --}}
        <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
            @foreach ($wrapTiles as [$icon, $label, $value, $note, $bar, $tone])
                <div class="ui-rise flex min-w-0 flex-col gap-1.5 rounded-xl border border-ui-line bg-ui-raised/60 p-3" style="--i: {{ $loop->index }}">
                    <div class="flex min-h-7 items-center gap-2">
                        <span class="{{ $tone }} grid size-7 shrink-0 place-items-center rounded-lg ring-1"><x-ui.icon :name="$icon" variant="micro" class="size-4" /></span>
                        <span class="line-clamp-2 min-w-0 break-words text-[11px] font-bold uppercase leading-tight text-ui-muted [hyphens:auto] sm:tracking-wide" lang="pl">{{ $label }}</span>
                    </div>
                    <b class="ui-num truncate font-display text-2xl leading-tight sm:text-3xl">{{ $value }}</b>
                    @if ($bar !== null)
                        <div class="h-1.5 overflow-hidden rounded-full bg-ui-line"><div class="ui-reveal h-full rounded-full bg-good" style="width: {{ max(0, min(100, $bar)) }}%"></div></div>
                    @endif
                    <span class="line-clamp-2 text-xs leading-snug text-ui-muted" title="{{ $note }}">{{ $note }}</span>
                </div>
            @endforeach
        </div>
    </div>

    @php
        $wrapBestTip = $wrap['best_tip'] ?? null;
        $wrapPlayer = $wrap['player'] ?? null;
        $wrapCompare = $wrap['compare'] ?? null;
        $wrapExtra = count(array_filter([$wrapBestTip, $wrapPlayer, $wrapCompare]));
    @endphp
    @if ($wrapExtra > 0)
        {{-- Najlepszy typ sezonu, ulubiony zawodnik (najwięcej wygranych z nim w składzie) i porównanie z innymi graczami (25.12.2026) --}}
        <div @class(['grid gap-3 border-t border-ui-line p-3 sm:p-4', 'md:grid-cols-2' => $wrapExtra === 2, 'md:grid-cols-2 lg:grid-cols-3' => $wrapExtra === 3])>
            @if ($wrapBestTip)
                <div class="ui-rise flex min-w-0 flex-col gap-2 rounded-xl border border-gold/30 bg-gold/10 p-3">
                    <p class="text-[11px] font-bold uppercase tracking-wide text-ui-muted">{{ __('Best tip of the season') }}</p>
                    <div class="flex items-center gap-3">
                        <span class="shrink-0 rounded-lg bg-gold px-2.5 py-1 font-display text-2xl font-bold tabular-nums text-zinc-900">{{ $wrapBestTip['score'] }}</span>
                        <div class="min-w-0">
                            <p class="truncate text-sm font-semibold" title="{{ $wrapBestTip['fixture'] }}">{{ $wrapBestTip['fixture'] }}, {{ __('Matchday :number', ['number' => $wrapBestTip['number']]) }}</p>
                            <p class="text-xs text-ui-muted">{!! __('exact score, only :percent of the players hit it', ['percent' => '<b class="text-ui-ink">' . $wrapBestTip['percent'] . '%</b>']) !!}</p>
                        </div>
                    </div>
                </div>
            @endif
            @if ($wrapPlayer)
                <div class="ui-rise flex min-w-0 items-center gap-3 rounded-xl border border-ui-line bg-ui-raised/60 p-3" style="--i: 1">
                    <span class="grid size-14 shrink-0 place-items-center rounded-full bg-gradient-to-b from-lech-500 to-lech-800 font-display text-lg font-bold text-white ring-2 ring-club/30">
                        {{ $wrapPlayer['number'] ?? mb_substr($wrapPlayer['name'], 0, 1) }}
                    </span>
                    <div class="min-w-0">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-ui-muted">{{ __('Favourite player') }}</p>
                        <p class="truncate font-display text-lg font-bold">{{ $wrapPlayer['name'] }}</p>
                        @php
                            // Ulubiony = najwięcej wygranych z nim w składzie; bez rozegranych meczów sama liczba kolejek w składzie.
                            $wrapPlayerNote = ($wrapPlayer['games'] ?? 0) > 0
                                ? trans_choice('wins: :wins of :count match|wins: :wins of :count matches', $wrapPlayer['games'], ['wins' => $wrapPlayer['wins'], 'count' => $wrapPlayer['games']])
                                : trans_choice('in the line-up :count time|in the line-up :count times', $wrapPlayer['matchdays'], ['count' => $wrapPlayer['matchdays']]);
                        @endphp
                        <p class="line-clamp-2 text-xs text-ui-muted">{{ $wrapPlayerNote }} · {{ __(':points pts for the team', ['points' => $wrapPlayer['points']]) }}</p>
                    </div>
                </div>
            @endif
            @if ($wrapCompare)
                @php
                    $compareMax = max(1, $wrapCompare['best']);
                    $compareRows = [
                        [__('You'), $wrap['points'], 'bg-club', true],
                        [__('average'), $wrapCompare['average'], 'bg-ui-muted/60', false],
                        [__('best'), $wrapCompare['best'], 'bg-gold', false],
                    ];
                @endphp
                <div class="ui-rise min-w-0 rounded-xl border border-ui-line bg-ui-raised/60 p-3" style="--i: 2">
                    <div class="flex flex-wrap items-baseline justify-between gap-x-2">
                        <p class="text-[11px] font-bold uppercase tracking-wide text-ui-muted">{{ __('Against the others') }}</p>
                        <p class="text-xs font-bold text-good">{{ __('better than :percent% of the players', ['percent' => $wrapCompare['better_than']]) }}</p>
                    </div>
                    <div class="mt-2 space-y-1.5 text-xs">
                        @foreach ($compareRows as [$label, $value, $tone, $mine])
                            <div class="grid grid-cols-[4.5rem_minmax(0,1fr)_2.75rem] items-center gap-2">
                                <span @class(['truncate', 'font-semibold' => $mine, 'text-ui-muted' => ! $mine])>{{ $label }}</span>
                                <div class="h-2 overflow-hidden rounded-full bg-ui-line"><div class="{{ $tone }} ui-reveal h-full rounded-full" style="--i: {{ $loop->index }}; width: {{ max(2, min(100, round($value / $compareMax * 100))) }}%"></div></div>
                                <span @class(['text-right tabular-nums', 'font-bold' => $mine, 'text-ui-muted' => ! $mine])>{{ $value }}</span>
                            </div>
                        @endforeach
                    </div>
                    <p class="mt-1.5 text-[11px] text-ui-muted">{{ trans_choice(':count player in the season|:count players in the season', $wrapCompare['players'], ['count' => $wrapCompare['players']]) }}</p>
                </div>
            @endif
        </div>
    @endif

    @if ($wrapTrophies !== [] || $wrapCups !== [])
        {{-- Trofea sezonu i wynik w pucharach --}}
        <div class="grid gap-3 border-t border-ui-line p-3 sm:p-4 @if ($wrapTrophies !== [] && $wrapCups !== []) lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] @endif">
            @if ($wrapTrophies !== [])
                <div class="min-w-0 rounded-xl border border-gold/30 bg-gold/10 p-3">
                    <p class="mb-2 text-[11px] font-bold uppercase tracking-wide text-ui-muted">{{ trans_choice('trophy of the season|trophies of the season', count($wrapTrophies)) }}</p>
                    <div class="flex flex-wrap items-end gap-x-4 gap-y-3">
                        @foreach ($wrapTrophies as $trophy)
                            <div class="ui-trophy-in flex w-20 flex-col items-center gap-1 text-center" style="--i: {{ $loop->index }}">
                                <div class="flex h-14 items-end">
                                    @if (isset($wrapIcons[$trophy['key']]))
                                        <img src="{{ $wrapIcons[$trophy['key']] }}" alt="{{ $trophy['label'] }}" class="h-full w-auto object-contain drop-shadow-md">
                                    @else
                                        <x-ui.icon name="trophy" class="h-full w-auto text-amber-500" />
                                    @endif
                                </div>
                                <span class="line-clamp-2 text-[11px] font-semibold leading-tight">{{ $trophy['label'] }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
            @if ($wrapCups !== [])
                <div class="min-w-0 space-y-1.5">
                    @foreach ($wrapCups as $cup)
                        <div @class(['flex items-center gap-3 rounded-xl border p-2.5', 'border-gold/40 bg-gold/10' => $cup['won'], 'border-ui-line bg-ui-raised/60' => ! $cup['won']])>
                            <span class="grid size-8 shrink-0 place-items-center">
                                @if (isset($wrapIcons[$cup['key']]))
                                    <img src="{{ $wrapIcons[$cup['key']] }}" alt="" class="max-h-8 w-auto object-contain">
                                @else
                                    <x-ui.icon name="trophy" variant="micro" class="size-5 text-ui-muted" />
                                @endif
                            </span>
                            <span class="min-w-0 flex-1 truncate text-sm font-semibold">{{ $cup['name'] }}</span>
                            <span @class(['shrink-0 truncate text-xs', 'font-bold text-gold' => $cup['won'], 'text-ui-muted' => ! $cup['won']])>{{ $cup['status'] }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if (isset($season) && $season instanceof \App\Models\Season && \App\Support\Modules::enabled(\App\Support\Modules::SEASON_CARDS))
        {{-- Gotowe grafiki z serwera (25.12.2026): zawsze ten sam układ, niezależnie od szerokości ekranu --}}
        @php
            $wrapCards = [
                ['x', __('Image for X'), 'arrow-down-tray'],
                ['post', __('Instagram post (4:5)'), 'arrow-down-tray'],
                ['story', __('Story (9:16)'), 'arrow-down-tray'],
            ];
            $wrapLink = route('team.show', ['user' => $team, 'widok' => 'przeglad', 'sezon' => $season->id]);
        @endphp
        <div class="flex flex-col gap-2 border-t border-ui-line p-3 sm:flex-row sm:flex-wrap sm:items-center sm:p-4" data-share-hide>
            <div class="grid flex-1 grid-cols-1 gap-2 sm:grid-cols-3">
                @foreach ($wrapCards as [$format, $label, $icon])
                    <a href="{{ route('og.season', ['user' => $team, 'season' => $season, 'format' => $format, 'pobierz' => 1]) }}" download
                        @class([
                            'inline-flex h-11 items-center justify-center gap-2 rounded-xl px-3 text-sm font-semibold transition',
                            'bg-club text-club-ink hover:brightness-110' => $loop->first,
                            'border border-ui-line hover:bg-ui-raised' => ! $loop->first,
                        ])>
                        <x-ui.icon :name="$icon" variant="micro" class="size-4 shrink-0" />
                        <span class="truncate">{{ $label }}</span>
                    </a>
                @endforeach
            </div>
            <x-share-link class="self-center text-ui-ink" :url="$wrapLink" :title="$title . ' · ' . $seasonTitle"
                :text="$post ?? __(':team in #LechTYPER: :points pts in :season', ['team' => $team->team_name ?: $team->name, 'points' => $wrap['points'], 'season' => $seasonTitle])" />
        </div>
    @endif
</section>
