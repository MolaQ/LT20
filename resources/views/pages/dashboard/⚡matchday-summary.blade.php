<?php

use App\Enums\CompetitionType;
use App\Enums\MatchdayStatus;
use App\Models\Matchday;
use App\Models\News;
use App\Models\Season;
use App\Support\Audit;
use App\Support\MatchdayGraphics;
use App\Support\MatchdayInsights;
use App\Support\MatchdaySummary;
use App\Support\NewsHtml;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Podsumowanie rozliczonej kolejki (Promocja → Podsumowanie kolejki): gotowy artykuł do zapisania jako szkic
 * aktualności i grafiki po meczu do mediów społecznościowych (wynik, typy kibiców, pytania, mokre szmaty,
 * odpadli z Ligi Legend, pod prąd, odznaki, wyścig o nagrody). Dane liczy App\Support\MatchdaySummary.
 */
new class extends Component {
    #[Url(as: 'matchday', except: 0)]
    public int $matchdayId = 0;

    public function mount(): void
    {
        if (!$this->matchdays->contains('id', $this->matchdayId)) {
            // Domyślnie ostatnia rozliczona kolejka.
            $this->matchdayId = (int) ($this->matchdays->last()?->id ?? 0);
        }
    }

    public function render(): View
    {
        return $this->view()->title(__('Matchday summary'));
    }

    /** Rozliczone kolejki bieżącego sezonu (a bez niego ostatniego). */
    #[Computed]
    public function matchdays()
    {
        $season = Season::current() ?? Season::orderByDesc('number')->first();

        return Matchday::where('season_id', $season?->id ?? 0)->where('status', MatchdayStatus::Played->value)
            ->whereNotNull('lech_goals')->whereNotNull('opponent_goals')
            ->orderBy('number')->get(['id', 'number', 'opponent']);
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        return Matchday::with('season')->where('status', MatchdayStatus::Played->value)->find($this->matchdayId);
    }

    #[Computed]
    public function article(): ?array
    {
        return $this->matchday ? MatchdaySummary::article($this->matchday) : null;
    }

    /** Zapisuje artykuł jako szkic aktualności (bez daty publikacji) i przechodzi do listy szkiców. */
    public function createDraft(): void
    {
        abort_unless(auth()->user()?->can(\App\Enums\Permission::NewsCreate->value), 403);
        $article = $this->article;
        if (!$article) {
            return;
        }

        // Schemat tytuł – lead – okładka – rozwinięcie (09.12.2026): pierwszy akapit jako lead, okładka z wynikiem.
        $split = \App\Support\NewsHtml::splitLead($article['body']);
        $news = News::create([
            'user_id' => auth()->id(), 'title' => $article['title'], 'lead' => $split['lead'], 'body' => $split['body'],
            'cover' => \App\Support\NewsCover::forMatchday($this->matchday, News::RECAP), 'published_at' => null,
        ]);
        Audit::log('news.created', null, [], $news->only(['title', 'published_at']), $news->title);

        $this->redirectRoute('dashboard.news', ['status' => 'draft'], navigate: true);
    }
}; ?>

@php
    $md = $this->matchday;
    $brand = config('club.brand.prefix') . config('club.brand.suffix');
    $site = parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name');
    $hashtag = config('club.hashtag') ? ' #' . config('club.hashtag') : '';
    $canNews = auth()->user()?->can(\App\Enums\Permission::NewsCreate->value);
@endphp

<div class="flex w-full flex-col gap-6" x-data="{ fmt: 'square' }">
    <x-admin-graphics-tabs />
    {{-- Baner (2.12.2026): kolejki jako przyciski (na telefonie przewijane w bok) i przełącznik formatu --}}
    <x-admin-hero :title="__('Matchday summary')" icon="document-text" :subtitle="__('An article for the website and images for social media after a settled matchday.')"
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

    @if (!$md)
        <x-ui.card>
            <x-ui.text>{{ __('No settled matchday in this season yet.') }}</x-ui.text>
        </x-ui.card>
    @else
        @php
            $tips = MatchdayInsights::tips($md);
            $fixture = $md->fixture;
            $club = (string) config('club.short_name');
            $article = $this->article;
            $top = '<div class="flex items-center justify-between text-[10px] font-bold uppercase tracking-widest"><span class="rounded bg-black/40 px-2 py-1">' . e($brand) . '</span><span class="rounded bg-black/40 px-2 py-1">' . e(__('Matchday :n', ['n' => $md->number])) . '</span></div>';
            $cta = '<div class="text-center text-[11px] font-semibold text-amber-300">' . e(__('Tip at :site', ['site' => $site])) . '</div>';
        @endphp

        {{-- Artykuł: podgląd i zapis jako szkic aktualności --}}
        <section class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <x-ui.heading size="lg" level="2">{{ __('Article') }}</x-ui.heading>
                @if ($canNews)
                    <x-ui.button variant="primary" icon="newspaper" wire:click="createDraft" wire:loading.attr="disabled">{{ __('Create a news draft') }}</x-ui.button>
                @endif
            </div>
            <x-ui.card class="space-y-3">
                <h3 class="text-xl font-black">{{ $article['title'] }}</h3>
                <div class="news-body max-w-3xl space-y-3 text-sm leading-relaxed [&_h2]:mt-4 [&_h2]:text-lg [&_h2]:font-bold [&_h3]:font-semibold [&_ol]:list-decimal [&_ol]:pl-5 [&_ul]:list-disc [&_ul]:pl-5">
                    {!! NewsHtml::render($article['body']) !!}
                </div>
                <x-ui.text class="text-xs">{{ __('The draft lands in News, where you can edit it and publish it.') }}</x-ui.text>
            </x-ui.card>
        </section>

        <section class="space-y-3">
            <x-ui.heading size="lg" level="2">{{ __('Images') }}</x-ui.heading>
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
                    {{-- Wynik, trafienia i najwięcej goli w kolejce --}}
                    @php
                        $score = $md->is_home ? $md->lech_goals . ' : ' . $md->opponent_goals : $md->opponent_goals . ' : ' . $md->lech_goals;
                        $scorers = MatchdayGraphics::scorers($md);
                    @endphp
                    <x-graphic-card :title="__('After the matchday')" :when="__('After the match')"
                        :text="trans_choice(':fixture :score. The exact score was hit by :exact player. Full results at :site.|:fixture :score. The exact score was hit by :exact players. Full results at :site.', (int) $tips['exact_count'], ['fixture' => $fixture, 'score' => $score, 'exact' => (int) $tips['exact_count'], 'site' => $site]) . $hashtag">
                        <div class="flex h-full flex-col p-4">
                            {!! $top !!}
                            <div class="mt-2 text-center text-[11px] uppercase tracking-widest text-lech-200">{{ $fixture }}</div>
                            <div class="text-center text-4xl font-black">{{ $score }}</div>
                            <div class="mt-2 grid grid-cols-2 gap-2 text-center text-[11px]">
                                <div class="rounded-lg bg-white/10 p-1">{{ __('Exact score') }}<br><b class="text-sm">{{ (int) $tips['exact_count'] }}</b></div>
                                <div class="rounded-lg bg-white/10 p-1">{{ __('Correct outcome') }}<br><b class="text-sm">{{ (int) $tips['outcome'] }}%</b></div>
                            </div>
                            @if ($scorers !== [])
                                <div class="mt-auto">
                                    <div class="text-[10px] uppercase tracking-wider text-lech-200">{{ __('Most goals in the matchday') }}</div>
                                    <div data-fit-list>
                                        @foreach ($scorers as $i => $row)
                                            <div class="flex items-center gap-1.5 text-xs"><span class="shrink-0">{{ $i + 1 }}.</span><x-crest :user-id="$row['user_id'] ?? null" :size="14" /><span class="min-w-0 flex-1 truncate">{{ $row['name'] }}</span><b>{{ $row['goals'] }}</b></div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                        </div>
                    </x-graphic-card>

                    {{-- Niebieski proporzec (27.12.2026): zmiana barw albo obrona w tej kolejce --}}
                    @if ($pennantMatch = \App\Support\Pennant::matchOf($md))
                        @include('partials.pennant-graphic', ['match' => $pennantMatch, 'after' => true])
                    @endif

                    {{-- Pod prąd: zwycięzcę typowała mniejszość, a ktoś trafił --}}
                    @php $against = MatchdayGraphics::against($md); @endphp
                    @if ($against)
                        <x-graphic-card :title="__('Against the tide')" :when="__('After the match')"
                            :text="__('Only :percent% tipped :outcome, and :names got it right. Respect!', ['percent' => $against['percent'], 'outcome' => $against['outcome'], 'names' => implode(', ', $against['names'])]) . $hashtag">
                            <div class="flex h-full flex-col p-4">
                                {!! $top !!}
                                <div class="mt-3 text-lg font-black leading-tight">{{ __('Against the tide') }}<br><span class="text-amber-300">{{ __('and they got it right!') }}</span></div>
                                <div class="my-auto">
                                    <div class="rounded-lg bg-white/10 p-2 text-xs">{{ __('Only :percent% tipped :outcome.', ['percent' => $against['percent'], 'outcome' => $against['outcome']]) }}<br>{{ $against['exact'] ? __('The exact score :score was hit by:', ['score' => $score]) : __('The winner was hit by:') }}</div>
                                    <div class="mt-2 space-y-0.5 text-sm font-semibold" data-fit-list>
                                        @foreach ($against['names'] as $name)
                                            <div class="truncate">{{ $name }}</div>
                                        @endforeach
                                        @if ($against['more'] > 0)
                                            <div class="text-xs font-normal text-lech-200">{{ __('and :n more', ['n' => $against['more']]) }}</div>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        </x-graphic-card>
                    @endif

                {{-- Odznaki kolejki: kto zdobył nową odznakę albo wyższy stopień po tej kolejce --}}
                @php $earnedBadges = \App\Support\Badges::earnedIn($md); @endphp
                @if ($earnedBadges !== [])
                    @php $shown = array_slice($earnedBadges, 0, 6); @endphp
                    <x-graphic-card :title="__('Badges of the matchday')" :when="__('After the match')"
                        :text="__('New badges after matchday :n: :list. Check yours at :site.', ['n' => $md->number, 'list' => collect($shown)->map(fn ($b) => $b['name'] . ' (' . $b['label'] . ')')->implode(', '), 'site' => $site]) . $hashtag"
                        :badge="count($earnedBadges) > 6 ? __('The image shows 6 of :n badges.', ['n' => count($earnedBadges)]) : ''">
                        <div class="flex h-full flex-col p-4">
                            {!! $top !!}
                            <div class="mt-3 text-lg font-black leading-tight">{{ __('Badges of the matchday') }}</div>
                            <div class="my-auto space-y-1.5" data-fit-list>
                                @foreach ($shown as $earned)
                                    <div class="flex items-center gap-2 rounded-lg bg-white/10 px-2 py-1 text-xs">
                                        <x-badge-icon :badge="$earned['badge']" :tier="$earned['tier']" :icon="$earned['icon']" class="size-7" />
                                        <div class="min-w-0 flex-1">
                                            <div class="truncate font-semibold">{{ $earned['name'] }}</div>
                                            <div class="truncate text-[10px] text-lech-200">{{ $earned['label'] }}</div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                            {!! $cta !!}
                        </div>
                    </x-graphic-card>
                @endif

                {{-- Wyścig o nagrody: liderzy po ostatniej rozliczonej kolejce --}}
                @php $leaders = $md->season ? MatchdayGraphics::awardLeaders($md->season) : []; @endphp
                @if ($leaders !== [])
                    <x-graphic-card :title="__('Race for the awards')" :when="__('After the match')"
                        :text="__('Race for the awards: :list. Check your place at :site.', ['list' => collect($leaders)->map(fn ($l) => $l['label'] . ' – ' . $l['name'])->implode(', '), 'site' => $site]) . $hashtag">
                        <div class="flex h-full flex-col p-4">
                            {!! $top !!}
                            <div class="mt-3 text-lg font-black leading-tight">{{ __('Race for the awards') }}</div>
                            <div class="my-auto space-y-1.5" data-fit-list>
                                @foreach ($leaders as $leader)
                                    <div class="rounded-lg bg-white/10 px-2 py-1.5 text-xs">
                                        <div class="text-[10px] uppercase tracking-wider text-amber-300">★ {{ $leader['label'] }}</div>
                                        <div class="flex items-center justify-between gap-2 font-semibold"><span class="flex min-w-0 items-center gap-1.5"><x-crest :user-id="$leader['user_id'] ?? null" :bot="$leader['bot'] ?? false" :size="14" /><span class="truncate">{{ $leader['name'] }}</span></span><span class="shrink-0 font-normal text-lech-200">{{ $leader['value'] }}</span></div>
                                    </div>
                                @endforeach
                            </div>
                            {!! $cta !!}
                        </div>
                    </x-graphic-card>
                @endif

                {{-- Wyniki sparingów kolejki (11.12.2026): najwięcej goli na górze, do 8 na grafice --}}
                @php $friendlyResults = \App\Support\Friendlies::results($md); @endphp
                @if ($friendlyResults !== [])
                    @php $shownFriendlies = array_slice($friendlyResults, 0, 8); @endphp
                    <x-graphic-card :title="__('Friendly results')" :when="__('After the match')"
                        :text="__('Friendlies of matchday :n: :list. Join the friendly pool at :site.', ['n' => $md->number, 'list' => collect($shownFriendlies)->map(fn ($r) => $r['home'] . ' ' . $r['home_goals'] . ':' . $r['away_goals'] . ' ' . $r['away'])->implode(', '), 'site' => $site]) . $hashtag"
                        :badge="count($friendlyResults) > 8 ? __('The image shows 8 of :n friendlies.', ['n' => count($friendlyResults)]) : ''">
                        <div class="flex h-full flex-col p-4">
                            {!! $top !!}
                            <div class="mt-3 text-lg font-black leading-tight">{{ __('Friendly results') }}</div>
                            <div class="my-auto space-y-1.5" data-fit-list>
                                @foreach ($shownFriendlies as $row)
                                    <div class="flex items-center gap-1.5 rounded-lg bg-white/10 px-2 py-1 text-xs font-semibold">
                                        <span class="flex min-w-0 flex-1 items-center justify-end gap-1"><span class="truncate">{{ $row['home'] }}</span><x-crest :user-id="$row['home_user']" :size="14" /></span>
                                        <span class="shrink-0 rounded bg-white px-1.5 font-black tabular-nums text-[#0b2f74]">{{ $row['home_goals'] }}:{{ $row['away_goals'] }}</span>
                                        <span class="flex min-w-0 flex-1 items-center gap-1"><x-crest :user-id="$row['away_user']" :bot="$row['away_bot'] !== null" :size="14" /><span class="truncate">{{ $row['away'] }}</span></span>
                                    </div>
                                @endforeach
                            </div>
                            {!! $cta !!}
                        </div>
                    </x-graphic-card>
                @endif

                {{-- Typy kibiców kontra rzeczywistość: najczęstsze wyniki z procentami, trafiony podświetlony --}}
                @php $scores = MatchdaySummary::scores($md); $score = MatchdaySummary::score($md); @endphp
                @if ($scores !== [])
                    <x-graphic-card :title="__('Fans vs reality')" :when="__('After the match')"
                        :text="__('Fans vs reality: the most popular tip was :top (:percent%), the match ended :score.', ['top' => $scores[0]['score'], 'percent' => $scores[0]['percent'], 'score' => $score]) . $hashtag">
                        <div class="flex h-full flex-col p-4">
                            {!! $top !!}
                            <div class="mt-3 text-lg font-black leading-tight">{{ __('Fans vs reality') }}</div>
                            <div class="text-xs text-lech-200">{{ $fixture }} {{ $score }}</div>
                            <div class="my-auto space-y-1.5" data-fit-list>
                                @foreach ($scores as $row)
                                    <div class="text-xs">
                                        <div class="flex justify-between"><span @class(['font-bold text-amber-300' => $row['hit']])>{{ $row['score'] }} {{ $row['hit'] ? '✓' : '' }}</span><b>{{ $row['percent'] }}%</b></div>
                                        <div class="mt-0.5 h-2 rounded-full bg-white/10"><div @class(['h-2 rounded-full', 'bg-amber-400' => $row['hit'], 'bg-sky-400' => !$row['hit']]) style="width: {{ max(2, $row['percent']) }}%"></div></div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </x-graphic-card>
                @endif

                {{-- Odpowiedzi na pytania: jedna grafika na zestaw, z poprawną odpowiedzią i odsetkiem trafień --}}
                @foreach (MatchdayGraphics::questions($md) as $set => $questions)
                    @php $setLabel = CompetitionType::tryFrom($set)?->label() ?? $set; @endphp
                    <x-graphic-card :title="__('Answers') . ': ' . $setLabel" :when="__('After the match')"
                        :text="__('Matchday :n questions (:set): how did you do? Check at :site.', ['n' => $md->number, 'set' => $setLabel, 'site' => $site]) . $hashtag">
                        <div class="flex h-full flex-col p-4">
                            {!! $top !!}
                            <div class="mt-3 text-lg font-black leading-tight">{{ __('Answers') }}<br><span class="text-sm font-bold text-lech-200">{{ $setLabel }}</span></div>
                            <div class="my-auto space-y-1.5" data-fit-list>
                                @foreach ($questions as $q)
                                    @php $right = $q['yes'] === null || $q['correct'] === null ? null : ($q['correct'] ? $q['yes'] : 100 - $q['yes']); @endphp
                                    <div class="rounded-lg bg-white/10 px-2 py-1.5 text-xs">
                                        <div class="flex items-start justify-between gap-2">
                                            <span class="leading-tight">{{ $q['text'] }}</span>
                                            @if ($q['correct'] !== null)
                                                <span @class(['shrink-0 rounded px-1.5 text-[10px] font-black', 'bg-emerald-400 text-lech-950' => $q['correct'], 'bg-red-400 text-white' => !$q['correct']])>{{ $q['correct'] ? __('Yes') : __('No') }}</span>
                                            @endif
                                        </div>
                                        @if ($right !== null)
                                            <div class="mt-0.5 text-[10px] text-lech-200" data-fit-detail>{{ __(':percent% answered right', ['percent' => $right]) }}</div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </x-graphic-card>
                @endforeach

                {{-- Mokre szmaty: ile drużyn przegrało z botem (09.12.2026: sama liczba i podział na rozgrywki, bez nazw drużyn) --}}
                @php
                    $rags = MatchdaySummary::wetRags($md);
                    $ragsBy = collect($rags)->countBy('competition')->sortDesc();
                @endphp
                <x-graphic-card :title="__('Wet rags')" :when="__('After the match')" background="linear-gradient(135deg, #1f2937 0%, #374151 50%, #0b1f4d 100%)"
                    :text="($rags === [] ? __('Nobody lost to a bot this time. The bots go home empty-handed!') : trans_choice('Matchday :n: :count team got hit with a wet rag by a bot.|Matchday :n: :count teams got hit with a wet rag by a bot.', count($rags), ['n' => $md->number, 'count' => count($rags)])) . $hashtag">
                    <div class="flex h-full flex-col p-4">
                        {!! $top !!}
                        <div class="mt-3 text-lg font-black leading-tight">🧽 {{ __('Wet rags') }}</div>
                        <div class="text-xs text-white/70">{{ __('Lost to a bot') }}</div>
                        @if ($rags === [])
                            <div class="my-auto text-center text-sm font-bold">{{ __('Nobody lost to a bot this time. The bots go home empty-handed!') }}</div>
                        @else
                            <div class="my-auto text-center">
                                <div class="text-6xl font-black leading-none tabular-nums text-amber-300">{{ count($rags) }}</div>
                                <div class="mt-1 text-sm font-bold">{{ trans_choice('team got hit with a wet rag|teams got hit with a wet rag', count($rags)) }}</div>
                                <div class="mt-3 space-y-1 text-left" data-fit-list>
                                    @foreach ($ragsBy as $competition => $n)
                                        <div class="flex justify-between gap-2 rounded-lg bg-white/10 px-2 py-1 text-xs"><span class="truncate">{{ $competition }}</span><b class="shrink-0 tabular-nums">{{ $n }}</b></div>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                </x-graphic-card>

                {{--
                    Puchary europejskie po fazie grupowej (09.12.2026): pary 1/8 finału i kto odpadł, w barwach rozgrywek.
                    Pojawiają się po przeliczeniu ostatniej kolejki grupowej (drabinka EuropeanCup::drawKnockout).
                --}}
                @foreach (MatchdayGraphics::europeanKnockout($md) as $cup)
                    @php
                        $cc = \App\Support\CompetitionColors::for($cup['key']);
                        $cupBg = 'linear-gradient(135deg, ' . $cc['bg1'] . ' 0%, ' . $cc['bg2'] . ' 100%)';
                    @endphp
                    <x-graphic-card :title="__('Round of 16') . ': ' . $cup['name']" :when="__('After the group stage')" :background="$cupBg"
                        :text="__(':competition, round of 16: :pairs. Who goes through?', ['competition' => $cup['name'], 'pairs' => collect($cup['pairs'])->map(fn ($p) => $p[0] . ' – ' . $p[2])->implode(', ')]) . $hashtag">
                        <div class="flex h-full flex-col p-4" style="color: {{ $cc['ink'] }}">
                            {!! $top !!}
                            <div class="mt-3 text-lg font-black leading-tight">{{ __('Round of 16') }}<br><span class="text-sm font-bold" style="color: {{ $cc['accent'] }}">{{ $cup['name'] }}</span></div>
                            <div class="my-auto space-y-1" data-fit-list>
                                @foreach ($cup['pairs'] as [$homeName, $homeAt, $awayName, $awayAt])
                                    <div class="grid grid-cols-[1fr_auto_1fr] items-center gap-1.5 rounded-lg bg-black/25 px-2 py-1 text-[11px] font-semibold">
                                        <span class="truncate text-right">{{ $homeName }} <span class="text-[9px] font-bold opacity-70">{{ $homeAt }}</span></span>
                                        <span class="text-[9px] font-black" style="color: {{ $cc['accent'] }}">VS</span>
                                        <span class="truncate"><span class="text-[9px] font-bold opacity-70">{{ $awayAt }}</span> {{ $awayName }}</span>
                                    </div>
                                @endforeach
                            </div>
                            <div class="text-center text-[10px] opacity-70">{{ __('A1 = winner of group A. A draw goes to the more experienced line-up, then to the earlier tip.') }}</div>
                        </div>
                    </x-graphic-card>

                    @if ($cup['out'] !== [])
                        <x-graphic-card :title="__('Out of :competition', ['competition' => $cup['name']])" :when="__('After the group stage')" :background="$cupBg"
                            :text="__('The adventure in :competition is over for: :names. Thanks for the fight!', ['competition' => $cup['name'], 'names' => collect($cup['out'])->map(fn ($o) => $o[0])->implode(', ')]) . $hashtag">
                            <div class="flex h-full flex-col p-4" style="color: {{ $cc['ink'] }}">
                                {!! $top !!}
                                <div class="mt-3 text-lg font-black leading-tight">{{ __('They say goodbye') }}<br><span class="text-sm font-bold" style="color: {{ $cc['accent'] }}">{{ $cup['name'] }}</span></div>
                                <div class="text-xs opacity-80">{{ __('5th and 6th places in the groups') }}</div>
                                <div class="my-auto grid grid-cols-2 gap-1.5" data-fit-list>
                                    @foreach ($cup['out'] as [$outName, $outAt])
                                        <div class="flex min-w-0 items-center gap-1.5 rounded-lg bg-black/25 px-2 py-1.5 text-xs font-semibold">
                                            <span class="shrink-0 rounded px-1 text-[9px] font-black" style="background: {{ $cc['accent'] }}; color: {{ $cc['bg1'] }}">{{ $outAt }}</span>
                                            <span class="truncate">{{ $outName }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </x-graphic-card>
                    @endif
                @endforeach

                {{-- Odpadli z Ligi Legend --}}
                @php $out = MatchdaySummary::legendsOut($md); @endphp
                @if ($out !== [])
                    <x-graphic-card :title="__('Out of the Legends League')" :when="__('After the match')"
                        :text="__('Two defeats in one matchday and the adventure is over for: :names.', ['names' => implode(', ', $out)]) . $hashtag"
                        :badge="count($out) > 8 ? __('The image shows 8 of :n teams.', ['n' => count($out)]) : ''">
                        <div class="flex h-full flex-col p-4">
                            {!! $top !!}
                            <div class="mt-3 text-lg font-black leading-tight">{{ __('Out of the Legends League') }}</div>
                            <div class="text-xs text-lech-200">{{ __('Two defeats in one matchday') }}</div>
                            <div class="my-auto space-y-1 text-sm font-semibold" data-fit-list>
                                @foreach (array_slice($out, 0, 8) as $name)
                                    <div class="truncate">✗ {{ $name }}</div>
                                @endforeach
                            </div>
                        </div>
                    </x-graphic-card>
                @endif
            </div>
        </section>
    @endif
</div>
