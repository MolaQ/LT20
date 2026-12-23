{{--
    Grafika „Moja kolejka” w formacie relacji 9:16 (09.12.2026): wyniki wszystkich pojedynków zespołu gracza w ostatniej
    przeliczonej kolejce (panele z App\Support\LiveTeam::view, zespół gracza po lewej), bilans i nagłówek dobrany do wyniku
    („Komplet zwycięstw!”, „Bot mnie ograł”…). Dla każdego (x-share-image free): każde udostępnienie reklamuje grę.
    Zmienne: $matchday, $team (nazwa zespołu), $panels.
    Pod grafiką „Udostępnij na X” jednym kliknięciem (x-share-on-x, 23.12.2026) z tekstem posta o wyniku i linkiem zapraszającym.
--}}
@props(['matchday', 'team', 'panels'])

@php
    $site = parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name');
    $rows = [];
    foreach ($panels as $panel) {
        $mine = (int) ($panel['fixture']['home']['now'] ?? 0);
        $theirs = (int) ($panel['fixture']['away']['now'] ?? 0);
        $winner = $panel['fixture']['winner'] ?? null;
        $result = match (true) {
            $winner === 'home' => 'W',
            $winner === 'away' => 'L',
            $mine > $theirs => 'W',
            $mine < $theirs => 'L',
            default => 'D',
        };
        $rows[] = [
            'competition' => (string) ($panel['competition'] ?? ''),
            'key' => (string) ($panel['trophy'] ?? 'league_1'),
            'score' => $mine . ':' . $theirs,
            'opponent' => (string) ($panel['away']['name'] ?? ''),
            'bot' => (bool) ($panel['away']['bot'] ?? false),
            'result' => $result,
        ];
    }
    $count = array_count_values(array_column($rows, 'result')) + ['W' => 0, 'D' => 0, 'L' => 0];
    $lostToBot = collect($rows)->contains(fn ($r) => $r['bot'] && $r['result'] === 'L');
    $headline = match (true) {
        $count['W'] === count($rows) => __('A clean sweep!'),
        $lostToBot => __('A bot beat me'),
        $count['W'] > $count['L'] => __('A good matchday'),
        $count['L'] === count($rows) => __('Not my day'),
        default => __('My matchday'),
    };
    // Tekst posta na X: nagłówek (poza ogólnym „Moja kolejka”), bilans kolejki i zaproszenie; link dokleja x-share-on-x.
    $lead = $headline === __('My matchday') ? '' : rtrim($headline, '.') . (preg_match('/[!?]$/u', $headline) ? ' ' : '. ');
    $post = $lead . __('My team :team in matchday :number (:fixture): wins :wins, draws :draws, defeats :defeats. Play with me!', [
        'team' => $team,
        'number' => $matchday->number,
        'fixture' => trim($matchday->fixture . ' ' . $matchday->scoreLine()),
        'wins' => $count['W'],
        'draws' => $count['D'],
        'defeats' => $count['L'],
    ]);
    $badge = ['W' => 'bg-emerald-500', 'D' => 'bg-slate-400', 'L' => 'bg-red-500'];
    $letter = ['W' => __('W'), 'D' => __('D'), 'L' => __('L')];
@endphp

<div id="my-matchday-story" data-share-target data-share-size="1080" class="relative mx-auto flex aspect-[9/16] w-[300px] flex-col overflow-hidden rounded-3xl bg-linear-to-b from-lech-900 via-lech-800 to-lech-600 p-5 text-white sm:w-[340px]">
    <div class="pointer-events-none absolute inset-0 bg-[repeating-linear-gradient(-60deg,rgb(255_255_255/0.045)_0_14px,transparent_14px_28px)]"></div>

    <div class="relative flex items-center justify-center gap-2">
        <x-app-logo-icon class="size-8 shrink-0 drop-shadow" />
        <span class="text-lg font-black tracking-tight">{{ config('club.brand.prefix') }}<span class=\"font-light text-blue-300\">{{ config('club.brand.suffix') }}</span></span>
    </div>

    <div class="relative mt-5 text-center">
        <div class="text-[11px] font-bold uppercase tracking-[0.25em] text-lech-100">{{ __('Matchday :number', ['number' => $matchday->number]) }} · {{ $matchday->fixture }} {{ $matchday->scoreLine() }}</div>
        <div class="pg-poster mt-2 text-4xl leading-none">{{ $headline }}</div>
        <div class="mt-1 truncate text-sm font-semibold text-white/80">{{ $team }}</div>
    </div>

    <div class="relative mt-4 flex justify-center gap-2 text-center">
        @foreach (['W', 'D', 'L'] as $r)
            <div class="w-16 rounded-xl bg-white/12 py-1.5 ring-1 ring-white/20">
                <div class="pg-poster text-2xl leading-none">{{ $count[$r] }}</div>
                <div class="text-[11px] font-bold uppercase tracking-wider text-white/70">{{ ['W' => __('wins'), 'D' => __('draws'), 'L' => __('defeats')][$r] }}</div>
            </div>
        @endforeach
    </div>

    <div class="relative my-auto space-y-1.5 py-3">
        @foreach (array_slice($rows, 0, 7) as $row)
            <div class="flex items-center gap-2 rounded-xl bg-white/10 px-2 py-1.5">
                <span class="h-7 w-1.5 shrink-0 rounded-full" style="background: {{ \App\Support\CompetitionColors::for($row['key'])['bg2'] }}"></span>
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-[11px] font-bold uppercase tracking-wide text-white/70">{{ $row['competition'] }}</span>
                    <span class="block truncate text-[13px] font-semibold">{{ __('vs :team', ['team' => $row['opponent']]) }}@if ($row['bot']) <x-ui.icon name="cpu-chip" variant="micro" class="inline size-3.5 text-amber-300" />@endif</span>
                </span>
                <span class="pg-poster shrink-0 rounded-lg bg-white px-1.5 text-xl leading-tight tabular-nums text-lech-900">{{ $row['score'] }}</span>
                <span class="grid size-6 shrink-0 place-items-center rounded-full text-[11px] font-black {{ $badge[$row['result']] }}">{{ $letter[$row['result']] }}</span>
            </div>
        @endforeach
    </div>

    <div class="relative rounded-2xl bg-white/12 px-4 py-3 text-center ring-1 ring-white/20">
        <div class="font-display text-lg font-extrabold">{{ __('How did your matchday go?') }}</div>
        <div class="text-sm font-semibold text-amber-300">{{ $site }}</div>
    </div>

    <x-share-image free invite :title="__('My matchday')" :post="$post" class="absolute end-3 top-3 text-white" />
</div>

<div class="mt-3 flex justify-center">
    <x-share-on-x for="#my-matchday-story" :title="__('My matchday')" :post="$post" />
</div>
