{{--
    Grafika 4:5 „Moje mecze” w barwach rozgrywek (07.12.2026): mecze zespołu gracza jeden pod drugim, wiersz na kolejkę
    (Liga Legend: dwa mecze w wierszu). Pasek z lewej i plakietka jak na /results: zielony = wygrana, szary = remis,
    czerwony = porażka, bursztynowy = przed meczem. Leży poza ekranem, przycisk udostępniania wskazuje ją przez data-share-for.
    Props: id, title (rozgrywki), team (nazwa zespołu), status (miejsce albo etap), colorKey (CompetitionColors),
    rounds: list<array{label: string, matches: list<array{rival: string, score: ?string, outcome: ?string}|null>}>
    (outcome: W, D, L albo null przed meczem; null zamiast meczu = puste miejsce), perRound (1 albo 2).
    owner (2.4.132): drużyna z grafiki (SeasonTeam albo User), a w meczach opcjonalnie rival_team: z nich ukryte oznaczenia
    graczy na X (x-x-mention), bo grafika nie ma herbów.
--}}
@props(['id', 'title', 'team', 'status' => '', 'colorKey' => 'league_1', 'rounds' => [], 'perRound' => 1, 'owner' => null])

@php
    $c = \App\Support\CompetitionColors::for($colorKey);
    $trophy = \App\Support\HallOfFame::iconUrls()[$colorKey] ?? null;
    $letters = ['W' => __('W'), 'D' => __('D'), 'L' => __('L')];
@endphp

<div class="pointer-events-none fixed top-0 -left-[20000px] w-[540px]" aria-hidden="true">
    <div id="{{ $id }}" class="pg mg" data-share-target data-share-size="1080"
        style="--mg-accent: {{ $c['accent'] }}; background: repeating-linear-gradient(-60deg, rgb(255 255 255 / 0.05) 0 3.7cqw, transparent 3.7cqw 7.4cqw), linear-gradient(160deg, {{ $c['bg1'] }}, {{ $c['bg2'] }}); color: {{ $c['ink'] }};">
        <div class="pg-head">
            <span class="pg-tag">{{ $status }}</span>
            <x-app-logo-icon class="pg-logo" />
        </div>
        @if ($trophy)
            <img src="{{ $trophy }}" alt="" class="pg-trophy">
        @endif
        <div class="pg-title {{ $trophy ? 'pg-with-trophy' : '' }}">
            <div class="pg-eyebrow mg-eyebrow">{{ $team }}</div>
            <div class="pg-poster {{ mb_strlen($title) > ($trophy ? 11 : 16) ? 'pg-long' : '' }}">{{ $title }}</div>
        </div>
        <div class="mg-list {{ $perRound > 1 ? 'mg-two' : '' }}">
            @foreach ($rounds as $round)
                <div class="mg-round">
                    <span class="pg-poster mg-label">{{ $round['label'] }}</span>
                    @foreach (range(0, $perRound - 1) as $slot)
                        @php
                            $m = $round['matches'][$slot] ?? null;
                            $state = $m ? ($m['outcome'] ?? 'P') : 'E';
                        @endphp
                        <span class="mg-match mg-{{ $state }}">
                            @if ($m)
                                <span class="mg-rival">{{ $m['rival'] }}</span>
                                <span class="pg-poster mg-score">{{ $m['score'] ?? '–' }}</span>
                                @if ($m['outcome'])
                                    <span class="mg-badge">{{ $letters[$m['outcome']] ?? '' }}</span>
                                @endif
                            @else
                                <span class="mg-rival">–</span>
                            @endif
                        </span>
                    @endforeach
                </div>
            @endforeach
        </div>
        <div class="pg-foot">
            <span>{{ config('club.hashtag') ? '#' . config('club.hashtag') : '' }}</span>
            <span class="pg-site">{{ parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name') }}</span>
        </div>
        {{-- Oznaczenia na X: drużyna z grafiki i rywale (bez powtórzeń, zbiera je resources/js/x-mentions.js) --}}
        @if ($owner)
            <x-x-mention :team="$owner" />
        @endif
        @foreach ($rounds as $round)
            @foreach ($round['matches'] as $m)
                @if (! empty($m['rival_team']))
                    <x-x-mention :team="$m['rival_team']" />
                @endif
            @endforeach
        @endforeach
        <div data-share-hide>{{ $slot }}</div>
    </div>
</div>
