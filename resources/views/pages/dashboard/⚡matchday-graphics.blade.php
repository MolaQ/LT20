<?php

use App\Enums\CompetitionType;
use App\Enums\MatchdayStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Support\MatchdayGraphics;
use App\Support\MatchdayInsights;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Grafiki kolejki do mediów społecznościowych (Promocja → Grafiki kolejki). Przed meczem: zapowiedź w barwach
 * drużyn, zmiana w kolejce (inny mecz w miejsce planowanego), pytania (jedna grafika na zestaw), typy kibiców, hity kolejki w grze i ostatnia prosta. Po meczu: wynik
 * z najlepszymi strzelcami, „pod prąd” i wyścig o nagrody. Między kolejkami: nowi gracze i ich ligi. Tylko odczyt; obrazki robi przycisk udostępniania.
 */
new class extends Component
{
    #[Url(as: 'matchday', except: 0)]
    public int $matchdayId = 0;

    public function mount(): void
    {
        if (! Matchday::whereKey($this->matchdayId)->exists()) {
            // Domyślnie najbliższa nierozegrana kolejka bieżącego sezonu, a bez niej ostatnia.
            $season = Season::current() ?? Season::orderByDesc('number')->first();
            $query = Matchday::where('season_id', $season?->id ?? 0);
            $this->matchdayId = (int) ((clone $query)->where('status', '!=', MatchdayStatus::Played->value)->orderBy('number')->value('id')
                ?? $query->orderByDesc('number')->value('id'));
        }
    }

    public function render(): View
    {
        return $this->view()->title(__('Matchday graphics'));
    }

    #[Computed]
    public function matchdays()
    {
        $season = Season::current() ?? Season::orderByDesc('number')->first();

        return Matchday::where('season_id', $season?->id ?? 0)->orderBy('number')->get(['id', 'number', 'opponent']);
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        return Matchday::with('season')->find($this->matchdayId);
    }

    #[Computed]
    public function teams(): array
    {
        return MatchdayGraphics::teams($this->matchday);
    }

    #[Computed]
    public function tips(): array
    {
        return MatchdayInsights::tips($this->matchday);
    }
}; ?>

@php
    $md = $this->matchday;
    $brand = config('club.brand.prefix') . config('club.brand.suffix');
    $site = parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name');
    $hashtag = config('club.hashtag') ? ' #' . config('club.hashtag') : '';
    // Pasy barw: równe odcinki w poziomie albo w pionie.
    $stripe = function (array $colors, string $dir = '90deg'): string {
        $n = count($colors);
        $parts = [];
        foreach (array_values($colors) as $i => $c) {
            $parts[] = $c . ' ' . round($i * 100 / $n, 2) . '% ' . round(($i + 1) * 100 / $n, 2) . '%';
        }

        return "linear-gradient($dir, " . implode(', ', $parts) . ')';
    };
@endphp

<div class="flex w-full flex-col gap-6" x-data="{ fmt: 'square' }">
    <x-admin-graphics-tabs />
    {{-- Baner (2.12.2026): kolejki jako przyciski (na telefonie przewijane w bok) i przełącznik formatu --}}
    <x-admin-hero :title="__('Matchday graphics')" icon="photo" :subtitle="__('Ready images for social media. The data updates itself: download the image or post it on X.')"
        :eyebrow="$md ? __('Matchday :number', ['number' => $md->number]) . ($md->opponent ? ' · ' . $md->opponent : '') : null">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
            @if ($this->matchdays->isNotEmpty())
                <nav class="-mx-1 flex min-w-0 flex-1 gap-1.5 overflow-x-auto px-1 pb-1" aria-label="{{ __('Matchday') }}">
                    @foreach ($this->matchdays as $option)
                        <button type="button" wire:click="$set('matchdayId', {{ $option->id }})" wire:key="mdo-{{ $option->id }}"
                            title="{{ filled($option->opponent) ? $option->opponent : '–' }}"
                            class="{{ $md?->id === $option->id ? 'bg-(--club-accent) text-(--club-deep)' : 'bg-white/10 text-white hover:bg-white/20' }} flex shrink-0 flex-col items-start rounded-xl px-3 py-1.5 text-start transition">
                            <span class="font-display text-base font-bold leading-none tabular-nums">{{ $option->number }}</span>
                            <span class="max-w-24 truncate text-[11px] opacity-80">{{ filled($option->opponent) ? $option->opponent : '–' }}</span>
                        </button>
                    @endforeach
                </nav>
            @endif
            <div class="inline-flex shrink-0 rounded-xl bg-white/10 p-1 text-sm font-semibold" role="group" aria-label="{{ __('Format') }}">
                <button type="button" class="rounded-lg px-3 py-1.5 transition" :class="fmt === 'square' ? 'bg-white text-(--club-deep)' : 'text-white/80'" @click="fmt = 'square'">{{ __('Square 1:1') }}</button>
                <button type="button" class="rounded-lg px-3 py-1.5 transition" :class="fmt === 'story' ? 'bg-white text-(--club-deep)' : 'text-white/80'" @click="fmt = 'story'">{{ __('Story 9:16') }}</button>
            </div>
        </div>
    </x-admin-hero>

    @if (!$md || !$md->isFilled())
        <x-ui.card>
            <x-ui.text>{{ __('Choose a matchday with a rival and a kickoff time.') }}</x-ui.text>
        </x-ui.card>
    @else
        @php
            $teams = $this->teams;
            $home = $teams['home'];
            $away = $teams['away'];
            $tips = $this->tips;
            $played = $md->lech_goals !== null && $md->opponent_goals !== null;
            $when = trim(($md->competitionLabel() ?? '') . ' · ' . $md->kickoff_at->translatedFormat('l H:i'), ' ·');
            $fixture = $home['name'] . ' – ' . $away['name'];
            $club = (string) config('club.short_name');
        @endphp

        {{-- Nagłówek każdej grafiki: marka gry i numer kolejki --}}
        @php
            $top = '<div class="flex items-center justify-between text-[10px] font-bold uppercase tracking-widest"><span class="rounded bg-black/40 px-2 py-1">' . e($brand) . '</span><span class="rounded bg-black/40 px-2 py-1">' . e(__('Matchday :n', ['n' => $md->number])) . '</span></div>';
            $cta = '<div class="text-center text-[11px] font-semibold text-amber-300">' . e(__('Tip at :site', ['site' => $site])) . '</div>';
        @endphp

        <section class="space-y-3">
            <x-ui.heading size="lg" level="2">{{ __('Before the match') }}</x-ui.heading>
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">

                {{-- Zapowiedź w barwach drużyn: dwie połowy po skosie i pasy barw dodatkowych wzdłuż cięcia --}}
                <x-graphic-card :title="__('Matchday preview')" :when="__('Before the match')" background="#061331"
                    :text="__(':fixture, :when. Tip the score and answer the questions at :site.', ['fixture' => $fixture, 'when' => $when, 'site' => $site]) . $hashtag">
                    <div class="absolute inset-0" style="background: {{ $home['colors'][0] }}; clip-path: polygon(0 0, 62% 0, 38% 100%, 0 100%)"></div>
                    <div class="absolute inset-0" style="background: {{ $away['colors'][0] }}; clip-path: polygon(62% 0, 100% 0, 100% 100%, 38% 100%)"></div>
                    <div class="absolute inset-0" style="background: {{ $stripe(array_slice($home['colors'], 1) ?: [$home['colors'][0]], '180deg') }}; clip-path: polygon(56% 0, 60% 0, 36% 100%, 32% 100%)"></div>
                    <div class="absolute inset-0" style="background: {{ $stripe(array_slice($away['colors'], 1) ?: [$away['colors'][0]], '180deg') }}; clip-path: polygon(64% 0, 68% 0, 44% 100%, 40% 100%)"></div>
                    <div class="absolute inset-0 bg-gradient-to-b from-black/25 via-transparent to-black/60"></div>
                    <div class="relative flex h-full flex-col p-4">
                        {!! $top !!}
                        @php
                            // Jedna wielkość nazw dla obu drużyn, według najdłuższego słowa (słowa się nie dzielą).
                            $longest = max(array_map('mb_strlen', preg_split('/\s+/u', $home['name'] . ' ' . $away['name']) ?: ['']));
                            $nameSize = match (true) { $longest <= 6 => 'text-lg', $longest <= 8 => 'text-base', $longest <= 10 => 'text-sm', default => 'text-xs' };
                        @endphp
                        {{-- Obie kolumny równej wysokości, nazwy dosunięte do dołu: paski barw w jednej linii przy dwuwierszowej nazwie --}}
                        <div class="my-auto flex items-stretch justify-between">
                            @foreach ([$home, $away] as $i => $team)
                                {{-- Bez herbów: duża nazwa w barwie napisu dla tła drużyny i pasek jej barw --}}
                                <div class="flex w-[40%] flex-col justify-end text-center">
                                    <div class="{{ $nameSize }} font-black uppercase leading-none tracking-tight break-words drop-shadow" style="color: {{ $team['ink'] }}">{{ $team['name'] }}</div>
                                    <div class="mx-auto mt-2 h-1.5 w-14 rounded-full ring-1 ring-black/20" style="background: {{ $stripe($team['colors']) }}"></div>
                                </div>
                                @if ($i === 0)
                                    <div class="grid size-10 shrink-0 self-center place-items-center rounded-full bg-lech-950 text-xs font-black text-amber-300 ring-2 ring-amber-300">VS</div>
                                @endif
                            @endforeach
                        </div>
                        <div class="rounded-lg bg-lech-950/90 p-2 text-center">
                            {{-- Rozgrywki i data; godzina tylko w linii o typowaniu (typowanie trwa do pierwszego gwizdka) --}}
                            <div class="text-[10px] uppercase tracking-wide text-lech-200">{{ trim(($md->competitionLabel() ?? '') . ' · ' . $md->kickoff_at->translatedFormat('l j.m'), ' ·') }}</div>
                            <div class="mt-0.5 text-xs font-bold">{{ __('Tips until :time', ['time' => $md->kickoff_at->translatedFormat('D H:i')]) }}</div>
                            <div class="text-[11px] text-lech-100">{{ __('score · questions · line-ups') }}</div>
                            <div class="mt-1">{!! $cta !!}</div>
                        </div>
                    </div>
                </x-graphic-card>

                {{-- Mecz o Niebieski proporzec w tej kolejce (27.12.2026): posiadacz i rywal, przy publikacji na X oznaczeni --}}
                @if ($pennantMatch = \App\Support\Pennant::matchOf($md))
                    @include('partials.pennant-graphic', ['match' => $pennantMatch, 'after' => false])
                @endif

                {{-- Zmiana w kolejce (23.12.2026): w kolejce wskoczył inny mecz (np. sparing zamiast meczu z Torreense).
                     Było (przekreślone) i jest (w barwach drużyn), a pod spodem, dokąd przeszedł poprzedni mecz. --}}
                @php $change = MatchdayGraphics::change($md); @endphp
                @if ($change)
                    @php
                        $was = $change['before'];
                        $wasFixture = $was['home']['name'] . ' – ' . $was['away']['name'];
                        $wasWhen = trim(($change['before_competition'] ?? '') . ' · ' . ($change['before_kickoff']?->translatedFormat('D j.m · H:i') ?? ''), ' ·');
                        $nowWhen = trim(($md->competitionLabel() ?? '') . ' · ' . $md->kickoff_at->translatedFormat('D j.m · H:i'), ' ·');
                        $movedNote = match (true) {
                            $change['moved_to'] !== null => __('The match with :rival moves to matchday :n.', ['rival' => $change['opponent'], 'n' => $change['moved_to']]),
                            $change['next_season'] => __('The match with :rival waits for the next season.', ['rival' => $change['opponent']]),
                            default => '',
                        };
                    @endphp
                    <x-graphic-card :title="__('Matchday change')" :when="__('Before the match')"
                        :text="__('Change in matchday :n! Instead of :before we play :after (:when).', ['n' => $md->number, 'before' => $wasFixture, 'after' => $fixture, 'when' => $nowWhen]) . ($movedNote !== '' ? ' ' . $movedNote . ' ' . __('Tips and squads go with their matches.') : '') . ' ' . __('Tip at :site', ['site' => $site]) . '.' . $hashtag"
                        :badge="($change['at'] ? __('Change from :date.', ['date' => $change['at']->translatedFormat('j.m H:i')]) . ' ' : '') . __('Shown when another match took the place of the planned one in this matchday.')">
                        <div class="flex h-full flex-col p-4">
                            {!! $top !!}
                            <div class="mt-3 text-2xl font-black uppercase leading-none text-amber-300">{{ __('Matchday change!') }}</div>
                            <div class="my-auto space-y-2">
                                {{-- Było: przekreślony mecz, przygaszony --}}
                                <div class="rounded-xl bg-white/10 px-3 py-2 ring-1 ring-white/15">
                                    <div class="text-[9px] font-bold uppercase tracking-widest text-white/60">{{ __('It was going to be') }}</div>
                                    <div class="text-sm font-black uppercase leading-tight text-white/70 line-through decoration-red-400 decoration-2">{{ $wasFixture }}</div>
                                    @if ($wasWhen !== '')
                                        <div class="text-[10px] text-white/50">{{ $wasWhen }}</div>
                                    @endif
                                </div>
                                <div class="flex justify-center">
                                    <div class="grid size-8 place-items-center rounded-full bg-amber-300 text-base font-black text-lech-950 ring-2 ring-lech-950">↓</div>
                                </div>
                                {{-- Jest: nowy mecz w barwach drużyn, po skosie jak w zapowiedzi --}}
                                <div class="relative overflow-hidden rounded-xl ring-2 ring-amber-300">
                                    <div class="absolute inset-0" style="background: {{ $home['colors'][0] }}; clip-path: polygon(0 0, 58% 0, 42% 100%, 0 100%)"></div>
                                    <div class="absolute inset-0" style="background: {{ $away['colors'][0] }}; clip-path: polygon(58% 0, 100% 0, 100% 100%, 42% 100%)"></div>
                                    <div class="absolute inset-0 bg-gradient-to-b from-black/10 to-black/45"></div>
                                    <div class="relative px-3 py-2">
                                        <div class="text-[9px] font-bold uppercase tracking-widest text-amber-300 drop-shadow">{{ __('Now we play') }}</div>
                                        <div class="flex items-center justify-between gap-2">
                                            @foreach ([$home, $away] as $i => $team)
                                                <div class="w-[44%] {{ $i === 0 ? 'text-left' : 'text-right' }}">
                                                    <div class="text-sm font-black uppercase leading-tight break-words drop-shadow" style="color: {{ $team['ink'] }}">{{ $team['name'] }}</div>
                                                    <div class="{{ $i === 0 ? '' : 'ml-auto' }} mt-1 h-1 w-10 rounded-full ring-1 ring-black/20" style="background: {{ $stripe($team['colors']) }}"></div>
                                                </div>
                                            @endforeach
                                        </div>
                                        <div class="mt-1 text-[10px] font-semibold text-white drop-shadow">{{ $nowWhen }}</div>
                                    </div>
                                </div>
                                @if ($movedNote !== '')
                                    <div class="text-center text-[11px] leading-tight text-lech-100">{{ $movedNote }}<br><span class="text-lech-200">{{ __('Tips and squads go with their matches.') }}</span></div>
                                @endif
                            </div>
                            {!! $md->isUpcoming() ? $cta : '' !!}
                        </div>
                    </x-graphic-card>
                @endif

                {{-- Odliczanie do meczu (11.12.2026): dni, godziny i minuty do pierwszego gwizdka w chwili zrobienia obrazka.
                     Kolejka publikacji na X (App\Support\XQueue) pokazuje ją raz na dobę aż do meczu. --}}
                @if ($md->kickoff_at->isFuture())
                    @php
                        $left = (int) now()->diffInMinutes($md->kickoff_at, true);
                        $countdown = [[intdiv($left, 1440), __('days')], [intdiv($left % 1440, 60), __('hours')], [$left % 60, __('min.')]];
                        $leftText = $left >= 1440
                            ? trans_choice(':n day|:n days|:n days', intdiv($left, 1440), ['n' => intdiv($left, 1440)])
                            : trans_choice(':n hour|:n hours|:n hours', max(1, intdiv($left, 60)), ['n' => max(1, intdiv($left, 60))]);
                    @endphp
                    <x-graphic-card :title="__('Countdown to the match')" :when="__('Before the match')"
                        :text="__(':left to :fixture. Tips are open until kick-off at :site.', ['left' => $leftText, 'fixture' => $fixture, 'site' => $site]) . $hashtag">
                        <div class="flex h-full flex-col p-4">
                            {!! $top !!}
                            <div class="mt-3 text-lg font-black leading-tight">{{ __('Countdown to the match') }}</div>
                            <div class="my-auto">
                                <div class="grid grid-cols-3 gap-2 text-center">
                                    @foreach ($countdown as [$value, $label])
                                        <div class="rounded-xl bg-white/10 px-1 py-3 ring-1 ring-white/20">
                                            <div class="text-4xl font-black leading-none tabular-nums text-amber-300">{{ str_pad((string) $value, 2, '0', STR_PAD_LEFT) }}</div>
                                            <div class="mt-1 text-[10px] font-bold uppercase tracking-wider text-white/80">{{ $label }}</div>
                                        </div>
                                    @endforeach
                                </div>
                                <div class="mt-3 text-center text-sm font-black uppercase leading-tight">{{ $fixture }}</div>
                                <div class="text-center text-[11px] text-lech-100">{{ trim(($md->competitionLabel() ?? '') . ' · ' . $md->kickoff_at->translatedFormat('l j.m · H:i'), ' ·') }}</div>
                            </div>
                            {!! $cta !!}
                        </div>
                    </x-graphic-card>
                @endif

                {{-- Pytania: jedna grafika na zestaw (liga, puchar, puchary europejskie, Liga Legend) --}}
                @foreach (MatchdayGraphics::questions($md) as $set => $questions)
                    @php
                        $setLabel = CompetitionType::tryFrom($set)?->label() ?? $set;
                        $closed = !$md->isUpcoming();
                    @endphp
                    <x-graphic-card :title="__('Questions') . ': ' . $setLabel" :when="__('Before the match')"
                        :text="__('Matchday :n questions (:set): yes or no? Answer at :site.', ['n' => $md->number, 'set' => $setLabel, 'site' => $site]) . $hashtag"
                        :badge="$closed ? __('Tipping is closed, so the image shows how the fans answered.') : ''">
                        <div class="flex h-full flex-col p-4">
                            {!! $top !!}
                            <div class="mt-3 text-lg font-black leading-tight">{{ trans_choice(':n question|:n questions', count($questions), ['n' => count($questions)]) }}<br><span class="text-sm font-bold text-lech-200">{{ $setLabel }}</span></div>
                            <div class="my-auto space-y-1.5" data-fit-list>
                                @foreach ($questions as $i => $q)
                                    <div class="rounded-lg bg-white/10 px-2 py-1.5 text-xs">
                                        <div class="flex items-center gap-2"><span class="grid size-5 shrink-0 place-items-center rounded-full bg-amber-400 text-[10px] font-bold text-lech-950">{{ $i + 1 }}</span><span class="leading-tight">{{ $q['text'] }}</span></div>
                                        @if ($closed && $q['yes'] !== null)
                                            <div class="mt-1 flex h-1.5 overflow-hidden rounded-full bg-white/15"><div class="bg-emerald-400" style="width: {{ $q['yes'] }}%"></div></div>
                                            <div class="mt-0.5 flex justify-between text-[10px] text-lech-200" data-fit-detail><span>{{ __('Yes') }} {{ $q['yes'] }}%</span><span>{{ __('No') }} {{ 100 - $q['yes'] }}%</span></div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                            {!! $closed ? '' : $cta !!}
                        </div>
                    </x-graphic-card>
                @endforeach

                {{-- Typy kibiców: paski w barwach drużyn (jasne barwy z obwódką) --}}
                @php
                    $count = max(1, $tips['count']);
                    $lechSide = $md->is_home ? $home : $away;
                    $rivalSide = $md->is_home ? $away : $home;
                    $bars = [
                        [$club, (int) round($tips['lech'] * 100 / $count), $lechSide['colors'][0]],
                        [__('A draw'), (int) round($tips['draw'] * 100 / $count), '#a3a3a3'],
                        [$md->opponent, (int) round($tips['opponent'] * 100 / $count), $rivalSide['colors'][0]],
                    ];
                    [$lechPercent, $drawPercent] = [$bars[0][1], $bars[1][1]];
                    // Paski w kolejności gospodarz – remis – gość.
                    if (! $md->is_home) {
                        $bars = array_reverse($bars);
                    }
                    $popular = $tips['popular'][0] ?? null;
                @endphp
                <x-graphic-card :title="__('How the fans tip')" :when="__('Before the match')"
                    :text="__('How do the fans tip :fixture? :lech% back :club, :draw% a draw. Add your tip at :site.', ['fixture' => $fixture, 'lech' => $lechPercent, 'club' => $club, 'draw' => $drawPercent, 'site' => $site]) . $hashtag"
                    :badge="$tips['count'] === 0 ? __('No tips yet.') : ''">
                    <div class="flex h-full flex-col p-4">
                        {!! $top !!}
                        <div class="mt-3 text-lg font-black leading-tight">{{ __('How do the fans tip?') }}</div>
                        <div class="my-auto space-y-2">
                            @foreach ($bars as [$label, $percent, $color])
                                <div class="text-xs">
                                    <div class="flex justify-between"><span>{{ $label }}</span><b>{{ $percent }}%</b></div>
                                    <div class="mt-0.5 h-2.5 rounded-full bg-white/10">
                                        {{-- Obwódka tylko dla jasnych barw drużyn; szary remis jej nie potrzebuje --}}
                                        <div class="h-2.5 rounded-full" style="width: {{ max(2, $percent) }}%; background: {{ $color }}; {{ $color !== '#a3a3a3' && MatchdayGraphics::isLight($color) ? 'box-shadow: inset 0 0 0 1px rgba(255,255,255,.9), 0 0 0 1px rgba(0,0,0,.35)' : '' }}"></div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        <div class="grid grid-cols-2 gap-2 text-center text-[11px]">
                            <div class="rounded-lg bg-white/10 p-1.5">{{ __('Most common tip') }}<br><b class="text-base">{{ $popular['score'] ?? '–' }}</b>@if ($popular) <span class="text-lech-200">{{ (int) round($popular['count'] * 100 / $count) }}%</span>@endif</div>
                            <div class="rounded-lg bg-white/10 p-1.5">{{ __('Tips') }}<br><b class="text-base">{{ number_format($tips['count'], 0, ',', ' ') }}</b></div>
                        </div>
                    </div>
                </x-graphic-card>

                {{--
                    Wiara kibiców w czasie (08.12.2026): udział typów na Lecha, remis i rywala od pierwszego do ostatniego typu,
                    jako pasma 100% (Lech na dole). Po prawej obecne wartości, pod wykresem zmiana wiary w Lecha.
                --}}
                @php
                    $belief = MatchdayInsights::belief($md);
                    $W = 300;
                    $H = 130;
                    $band = function (array $points, int $low, int $high) use ($W, $H): string {
                        $n = count($points);
                        $top = [];
                        $bottom = [];
                        foreach ($points as $i => $p) {
                            $x = round($n > 1 ? $i * $W / ($n - 1) : 0, 1);
                            $under = array_sum(array_slice($p, 0, $low));
                            $over = array_sum(array_slice($p, 0, $high));
                            $bottom[] = $x . ',' . round($H - $under * $H / 100, 1);
                            $top[] = $x . ',' . round($H - $over * $H / 100, 1);
                        }

                        return implode(' ', array_merge($top, array_reverse($bottom)));
                    };
                    $beliefColors = [$lechSide['colors'][0], '#737373', $rivalSide['colors'][0]];
                    if (strtolower($beliefColors[0]) === strtolower($beliefColors[2])) {
                        $beliefColors[2] = $rivalSide['colors'][1] ?? '#ef4444';
                    }
                    $firstBelief = $belief['points'][0] ?? [0, 0, 0];
                    $lastBelief = $belief === [] ? [0, 0, 0] : $belief['points'][count($belief['points']) - 1];
                @endphp
                <x-graphic-card :title="__('Belief of the fans over time')" :when="__('Before the match')"
                    :text="$belief === [] ? '' : __('Belief of the fans in :club: :from% at the start, :to% now (:count tips). Add yours at :site.', ['club' => $club, 'from' => $firstBelief[0], 'to' => $lastBelief[0], 'count' => $belief['count'], 'site' => $site]) . $hashtag"
                    :badge="$belief === [] ? __('At least two tips are needed for the chart.') : __('Each tip counts from the moment it was first saved, with its current score.')">
                    <div class="flex h-full flex-col p-4">
                        {!! $top !!}
                        <div class="mt-3 text-lg font-black leading-tight">{{ __('Belief of the fans') }}</div>
                        <div class="text-xs text-lech-200">{{ $fixture }}</div>
                        @if ($belief !== [])
                            <div class="my-auto">
                                <div class="flex items-stretch gap-2">
                                    <svg viewBox="0 0 {{ $W }} {{ $H }}" preserveAspectRatio="none" class="h-32 min-w-0 flex-1 overflow-hidden rounded-lg">
                                        @foreach ([[0, 1], [1, 2], [2, 3]] as $k => [$low, $high])
                                            <polygon points="{{ $band($belief['points'], $low, $high) }}" fill="{{ $beliefColors[$k] }}" />
                                        @endforeach
                                        @foreach ([25, 50, 75] as $line)
                                            <line x1="0" x2="{{ $W }}" y1="{{ $H - $line * $H / 100 }}" y2="{{ $H - $line * $H / 100 }}" stroke="rgba(0,0,0,.25)" stroke-width="1" stroke-dasharray="3 4" vector-effect="non-scaling-stroke" />
                                        @endforeach
                                    </svg>
                                    <div class="flex w-16 shrink-0 flex-col-reverse justify-between text-[10px] leading-tight">
                                        @foreach ([[$club, $lastBelief[0]], [__('A draw'), $lastBelief[1]], [$md->opponent, $lastBelief[2]]] as $k => [$label, $value])
                                            <div><span class="mr-1 inline-block size-2 rounded-sm" style="background: {{ $beliefColors[$k] }}"></span><b class="text-xs">{{ $value }}%</b><div class="truncate text-lech-200">{{ $label }}</div></div>
                                        @endforeach
                                    </div>
                                </div>
                                <div class="mt-1 flex justify-between text-[10px] text-lech-200">
                                    <span>{{ $belief['from']->translatedFormat('D H:i') }}</span><span>{{ $belief['to']->translatedFormat('D H:i') }}</span>
                                </div>
                            </div>
                            <div class="rounded-lg bg-white/10 p-2 text-center text-xs">
                                {{ __('Belief in :club', ['club' => $club]) }}:
                                <b>{{ $firstBelief[0] }}%</b> → <b class="text-base">{{ $lastBelief[0] }}%</b>
                                @if ($lastBelief[0] !== $firstBelief[0])
                                    <span class="{{ $lastBelief[0] > $firstBelief[0] ? 'text-emerald-300' : 'text-red-300' }}">{{ $lastBelief[0] > $firstBelief[0] ? '▲' : '▼' }}{{ abs($lastBelief[0] - $firstBelief[0]) }}</span>
                                @endif
                            </div>
                        @else
                            <div class="my-auto text-center text-sm text-lech-200">{{ __('At least two tips are needed for the chart.') }}</div>
                        @endif
                        {!! $cta !!}
                    </div>
                </x-graphic-card>

                {{-- Hity kolejki w grze (4.12.2026): bloki w barwach rozgrywek, dwie kolumny, najchętniej pary ludzi --}}
                @php $hits = MatchdayGraphics::hits($md); @endphp
                <x-graphic-card :title="__('Top games of the matchday')" :when="__('Before the match')"
                    :text="__('Top games of matchday :n in the game: :games. Follow them at :site.', ['n' => $md->number, 'games' => collect($hits)->map(fn ($h) => $h['competition'] . ': ' . $h['home'] . ' – ' . $h['away'])->implode(', '), 'site' => $site]) . $hashtag"
                    :badge="$hits === [] ? __('No fixtures in this matchday yet.') : __('Chosen automatically, human pairs first: the league leader against the runner-up (from Ekstraklasa down, otherwise 1st against 3rd), Liga Legend 1st against 2nd, the Puchar Polski pair with the lowest list positions, one pair from each European cup plus the next best one, and the friendly of the highest placed players.') . ' ' . __('With an odd number one more league game is added, so the rows are full.') . ' ' . __('Percentages: chance to win from the averages of both teams in the last :n settled matchdays, attack minus the rival\'s defence (the rest is a draw).', ['n' => MatchdayGraphics::CHANCE_MATCHDAYS])">
                    <div class="flex h-full flex-col p-4">
                        {!! $top !!}
                        <div class="mt-2 text-lg font-black leading-tight">{{ __('Top games of the matchday') }}</div>
                        <div class="my-auto grid grid-cols-2 gap-1.5" data-fit-list>
                            @foreach ($hits as $i => $hit)
                                @php $c = \App\Support\CompetitionColors::for($hit['key']); @endphp
                                <div class="{{ $loop->last && count($hits) % 2 === 1 ? 'col-span-2' : '' }} min-w-0 rounded-lg px-2 py-1"
                                    style="background: linear-gradient(120deg, {{ $c['bg1'] }}, {{ $c['bg2'] }}); color: {{ $c['ink'] }}; box-shadow: inset 0 0 0 1.5px {{ $c['accent'] }};">
                                    <div class="truncate text-[8px] font-bold uppercase tracking-wider" style="color: {{ $c['accent'] }}">{{ $hit['competition'] }}</div>
                                    {{-- Bez „vs” (11.12.2026); szansa na wygraną ze średnich z ostatnich kolejek --}}
                                    @php $hasNotes = $hit['home_note'] !== '' || $hit['away_note'] !== ''; @endphp
                                    @foreach ([[$hit['home'], $hit['home_note'], $hit['home_user'] ?? null, $hit['home_bot'] ?? false, $hit['home_chance'] ?? null], [$hit['away'], $hit['away_note'], $hit['away_user'] ?? null, $hit['away_bot'] ?? false, $hit['away_chance'] ?? null]] as $j => [$name, $note, $crestUser, $crestBot, $chance])
                                        {{-- Przed nazwą pozycja (liga, Liga Legend, grupa), numer na liście (puchary, sparing); z prawej mała szansa na wygraną --}}
                                        <div class="flex items-center justify-between gap-1 text-[10px] font-bold leading-tight">
                                            <span class="flex min-w-0 items-center gap-1">
                                                @if ($hasNotes)<span class="w-4 shrink-0 text-right text-[7px] font-semibold tabular-nums opacity-80">{{ $note }}</span>@endif
                                                <x-crest :user-id="$crestUser" :bot="$crestBot" :size="11" /><span class="truncate">{{ $name }}</span>
                                            </span>
                                            @if ($chance !== null)<span class="shrink-0 rounded bg-black/30 px-0.5 text-[6px] font-bold tabular-nums opacity-90" title="{{ __('Chance to win') }}">{{ $chance }}%</span>@endif
                                        </div>
                                    @endforeach
                                </div>
                            @endforeach
                        </div>
                        {!! $cta !!}
                    </div>
                </x-graphic-card>

                {{-- Nowi gracze: kto dołączył po poprzedniej kolejce i do której ligi trafił --}}
                @php
                    $newcomers = MatchdayGraphics::newcomers($md);
                    $after = max(1, $md->number - 1);
                @endphp
                <x-graphic-card :title="__('New players')" :when="__('Between matchdays')"
                    :text="$newcomers === [] ? '' : __('New in the game after matchday :n: :list. Welcome! Join at :site.', ['n' => $after, 'list' => collect($newcomers)->map(fn ($n) => $n['team'] . ' (' . $n['league'] . ')')->implode(', '), 'site' => $site]) . $hashtag"
                    :badge="$newcomers === [] ? __('Nobody has joined since the previous matchday.') : (count($newcomers) > 8 ? __('The image shows 8 of :n teams.', ['n' => count($newcomers)]) : '')">
                    <div class="flex h-full flex-col p-4">
                        {!! $top !!}
                        <div class="mt-3 text-lg font-black leading-tight">{{ __('Welcome to the game!') }}</div>
                        <div class="text-xs text-lech-200">{{ trans_choice(':count new player after matchday :n|:count new players after matchday :n', count($newcomers), ['n' => $after]) }}</div>
                        <div class="my-auto space-y-1.5" data-fit-list>
                            @foreach (array_slice($newcomers, 0, 8) as $newcomer)
                                <div class="flex items-center justify-between gap-2 rounded-lg bg-white/10 px-2 py-1.5 text-xs">
                                    <span class="flex min-w-0 items-center gap-1.5"><x-crest :user-id="$newcomer['user_id'] ?? null" :size="16" /><span class="truncate font-semibold">{{ $newcomer['team'] }}</span></span>
                                    <span class="shrink-0 text-[10px] uppercase tracking-wider text-amber-300">{{ $newcomer['league'] }}</span>
                                </div>
                            @endforeach
                            @if (count($newcomers) > 8)
                                <div class="text-center text-xs text-lech-200">{{ __('and :n more', ['n' => count($newcomers) - 8]) }}</div>
                            @endif
                        </div>
                        {!! $cta !!}
                    </div>
                </x-graphic-card>

                {{-- Ostatnia prosta: czas do końca typowania i liczba typów --}}
                @php
                    $progress = MatchdayGraphics::progress($md);
                    $left = $md->isUpcoming() ? now()->diff($md->kickoff_at) : null;
                    $hours = $left ? $left->days * 24 + $left->h : 0;
                @endphp
                <x-graphic-card :title="__('Final stretch')" :when="__('Match day')"
                    :text="__('The clock is ticking: :tips are in, :missing are still missing. Tip :fixture at :site.', ['tips' => trans_choice(':count tip|:count tips', $progress['tips']), 'missing' => trans_choice(':count missing player|:count missing players', $progress['missing']), 'fixture' => $fixture, 'site' => $site]) . $hashtag">
                    <div class="flex h-full flex-col p-4">
                        {!! $top !!}
                        <div class="my-auto text-center">
                            @if ($left)
                                <div class="text-xs uppercase tracking-widest text-lech-200">{{ __('Until tipping closes') }}</div>
                                <div class="mt-2 flex justify-center gap-2">
                                    @foreach ([[$hours, __('hrs')], [$left->i, __('min')]] as [$value, $unit])
                                        <div class="rounded-lg bg-white/10 px-3 py-2"><div class="text-3xl font-black">{{ str_pad((string) $value, 2, '0', STR_PAD_LEFT) }}</div><div class="text-[10px] text-lech-200">{{ $unit }}</div></div>
                                    @endforeach
                                </div>
                            @else
                                <div class="text-sm font-bold">{{ __('Tipping is closed') }}</div>
                            @endif
                            <div class="mt-4 text-sm">{{ trans_choice(':n tip is already in|:n tips are already in', $progress['tips'], ['n' => number_format($progress['tips'], 0, ',', ' ')]) }}</div>
                            <div class="mx-auto mt-1 h-2 w-4/5 rounded-full bg-white/10"><div class="h-2 rounded-full bg-amber-400" style="width: {{ $progress['percent'] }}%"></div></div>
                            <div class="mt-1 text-[11px] text-lech-200">{{ __(':percent% of players · :missing still missing', ['percent' => $progress['percent'], 'missing' => $progress['missing']]) }}</div>
                        </div>
                        {!! $cta !!}
                    </div>
                </x-graphic-card>
            </div>
        </section>

        {{-- Najskuteczniejszy typer: bieżący sezon i cała historia, top 5 (typ co najmniej w połowie rozliczonych kolejek) --}}
        <section class="space-y-3">
            <x-ui.heading size="lg" level="2">{{ __('Rankings') }}</x-ui.heading>
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
                @foreach ([[$md->season, __('Season :n', ['n' => $md->season?->number])], [null, __('All seasons')]] as [$scope, $scopeLabel])
                    @php
                        $best = \App\Support\HomeStats::accuracy($scope);
                        $rowsText = collect($best['rows'] ?? [])->map(fn ($r, $i) => ($i + 1) . '. ' . $r['team'] . ' ' . $r['percent'] . '%')->implode(', ');
                    @endphp
                    <x-graphic-card :title="__('Top tipster') . ' · ' . $scopeLabel" :when="__('Between matchdays')"
                        :text="$best ? __('Top tipsters (:scope): :list. Most right outcomes, with a tip in at least 3 of 4 matchdays. Tip at :site.', ['scope' => $scopeLabel, 'list' => $rowsText, 'site' => $site]) . $hashtag : ''"
                        :badge="$best ? __('Share of right outcomes; a tie goes to more tips. Only players with a tip in at least :min of :n settled matchdays.', ['min' => $best['min'], 'n' => $best['matchdays']]) : __('No settled matchdays yet.')">
                        <div class="flex h-full flex-col p-4">
                            <div class="flex items-center justify-between text-[10px] font-bold uppercase tracking-widest"><span class="rounded bg-black/40 px-2 py-1">{{ $brand }}</span><span class="rounded bg-black/40 px-2 py-1">{{ $scopeLabel }}</span></div>
                            <div class="mt-3 text-lg font-black leading-tight">{{ __('Top tipster') }}</div>
                            <div class="text-xs text-lech-200">{{ __('right outcomes') }}@if ($best) · {{ trans_choice('after :count matchday|after :count matchdays', $best['matchdays'], ['count' => $best['matchdays']]) }}@endif</div>
                            @if ($best && ($leader = $best['rows'][0] ?? null))
                                <div class="mt-3 rounded-xl bg-amber-400 px-3 py-2 text-lech-950">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="flex min-w-0 items-center gap-1.5"><x-crest :user-id="$leader['user_id'] ?? null" :size="22" /><span class="truncate text-base font-black">👑 {{ $leader['team'] }}</span></span>
                                        <span class="text-2xl font-black tabular-nums">{{ $leader['percent'] }}%</span>
                                    </div>
                                    <div class="text-[11px] font-semibold">{{ __(':hits of :tips outcomes', ['hits' => $leader['outcome'], 'tips' => $leader['tips']]) }}</div>
                                </div>
                            @endif
                            <div class="my-auto space-y-1.5" data-fit-list>
                                @foreach (array_slice($best['rows'] ?? [], 1) as $i => $row)
                                    <div class="flex items-center gap-2 rounded-lg bg-white/10 px-2 py-1.5 text-xs">
                                        <span class="grid size-5 shrink-0 place-items-center rounded-full bg-white/20 text-[10px] font-bold">{{ $i + 2 }}</span>
                                        <x-crest :user-id="$row['user_id'] ?? null" :size="16" />
                                        <span class="min-w-0 flex-1 truncate font-semibold">{{ $row['team'] }}</span>
                                        <span class="shrink-0 text-[10px] text-lech-200">{{ $row['outcome'] }}/{{ $row['tips'] }}</span>
                                        <b class="w-9 shrink-0 text-right tabular-nums">{{ $row['percent'] }}%</b>
                                    </div>
                                @endforeach
                            </div>
                            {!! $cta !!}
                        </div>
                    </x-graphic-card>
                @endforeach
            </div>
        </section>

        {{-- Najbardziej doświadczone kadry (09.12.2026): suma doświadczenia zawodników Lecha w klubach graczy --}}
        @php $experienced = MatchdayGraphics::experiencedTeams(); @endphp
        <section class="space-y-3">
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
                <x-graphic-card :title="__('Most experienced squads')" :when="__('Between matchdays')"
                    :text="$experienced === [] ? '' : __('The most experienced squads in #LechTYPER: :list. Experience decides drawn cup ties! Play at :site.', ['list' => collect($experienced)->take(5)->map(fn ($t, $i) => ($i + 1) . '. ' . $t['team'] . ' ' . \App\Support\PlayerGraphics::format($t['total']))->implode(', '), 'site' => $site]) . $hashtag"
                    :badge="$experienced === [] ? __('No experience collected yet.') : __('Sum of the experience of Lech players in the club, all seasons. Players only, without bots.')">
                    <div class="flex h-full flex-col p-4">
                        <div class="flex items-center justify-between text-[10px] font-bold uppercase tracking-widest"><span class="rounded bg-black/40 px-2 py-1">{{ $brand }}</span><span class="rounded bg-black/40 px-2 py-1">{{ __('All seasons') }}</span></div>
                        <div class="mt-3 text-lg font-black leading-tight">{{ __('Most experienced squads') }}</div>
                        <div class="text-xs text-lech-200">{{ __('sum of the experience of Lech players in the club') }}</div>
                        @if ($leader = $experienced[0] ?? null)
                            <div class="mt-3 rounded-xl bg-amber-400 px-3 py-2 text-lech-950">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="flex min-w-0 items-center gap-1.5"><x-crest :user-id="$leader['user_id'] ?? null" :size="22" /><span class="truncate text-base font-black">🎖️ {{ $leader['team'] }}</span></span>
                                    <span class="text-2xl font-black tabular-nums">{{ \App\Support\PlayerGraphics::format($leader['total']) }}</span>
                                </div>
                                <div class="text-[11px] font-semibold">{{ trans_choice(':count player with experience|:count players with experience', $leader['players'], ['count' => $leader['players']]) }}</div>
                            </div>
                        @endif
                        <div class="my-auto space-y-1.5" data-fit-list>
                            @foreach (array_slice($experienced, 1) as $i => $row)
                                <div class="flex items-center gap-2 rounded-lg bg-white/10 px-2 py-1.5 text-xs">
                                    <span class="grid size-5 shrink-0 place-items-center rounded-full bg-white/20 text-[10px] font-bold">{{ $i + 2 }}</span>
                                    <x-crest :user-id="$row['user_id'] ?? null" :size="16" />
                                    {{-- Nazwa drużyny najważniejsza (11.12.2026): pełna szerokość, liczba zawodników pod nią --}}
                                    <span class="min-w-0 flex-1 leading-tight">
                                        <span class="block truncate font-semibold">{{ $row['team'] }}</span>
                                        <span class="block text-[10px] text-lech-200">{{ trans_choice(':count player with experience|:count players with experience', $row['players'], ['count' => $row['players']]) }}</span>
                                    </span>
                                    <b class="w-12 shrink-0 text-right tabular-nums">{{ \App\Support\PlayerGraphics::format($row['total']) }}</b>
                                </div>
                            @endforeach
                        </div>
                        {!! $cta !!}
                    </div>
                </x-graphic-card>
            </div>
        </section>

        <x-ui.callout icon="newspaper">
            {{ __('Images after the match (result, against the tide, badges, award race) are on the matchday summary page.') }}
            <a href="{{ route('dashboard.matchday-summary', ['matchday' => $md->id]) }}" wire:navigate class="font-bold text-club hover:underline">{{ __('Matchday summary') }}</a>
        </x-ui.callout>
    @endif
</div>
