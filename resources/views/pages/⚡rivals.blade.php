<?php

use App\Models\Matchday;
use App\Support\RivalPages;
use App\Support\Seo;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Rywale Lecha (25.12.2026): lista rywali z meczów gry (/rywale) i strona jednego rywala (/rywale/legia-warszawa)
 * z najbliższym meczem i typami kibiców, bilansem Lecha w grze, historią meczów z typami i najlepszymi typerami
 * na tego rywala (App\Support\RivalPages). Publiczne, pod wyszukiwarki i do udostępniania przed meczem.
 */
new #[Layout('layouts::public')] class extends Component {
    public ?string $slug = null;

    public function mount(?string $slug = null): void
    {
        $this->slug = $slug;
        abort_if($slug !== null && RivalPages::nameFor($slug) === null, 404);
    }

    public function render(): View
    {
        $club = (string) config('club.name', 'Lech Poznań');

        if ($this->slug === null) {
            Seo::description(__('All rivals of :club in the predictor: fan tips before every match, results and the best tipsters against each club.', ['club' => $club]));

            return $this->view()->title(__('Rivals of :club: fan tips and results', ['club' => $club]));
        }

        $name = (string) RivalPages::nameFor($this->slug);
        $next = $this->next();
        $crowd = $next ? RivalPages::crowd($next) : null;
        Seo::description($crowd && $crowd['lech'] !== null
            ? __(':fixture on :date: :lech% of fans tip a win for :club, :draw% a draw, :rival% a win for :name. Make your tip for free.', [
                'fixture' => $next->fixture, 'date' => $next->kickoff_at?->translatedFormat('j F'), 'lech' => $crowd['lech'],
                'draw' => $crowd['draw'], 'rival' => $crowd['opponent'], 'club' => config('club.short_name', 'Lech'), 'name' => $name])
            : __(':club against :name in the predictor: how the fans tip, the record in the game and the best tipsters against :name.', ['club' => $club, 'name' => $name]));
        Seo::image(route('og.rival', ['slug' => $this->slug]));
        if ($next && $next->kickoff_at) {
            $teams = $next->is_home ? [$club, $name] : [$name, $club];
            Seo::schema([
                '@type' => 'SportsEvent',
                'name' => $next->fixture,
                'startDate' => $next->kickoff_at->toIso8601String(),
                'sport' => 'Soccer',
                'homeTeam' => ['@type' => 'SportsTeam', 'name' => $teams[0]],
                'awayTeam' => ['@type' => 'SportsTeam', 'name' => $teams[1]],
                'url' => route('rivals', ['slug' => $this->slug]),
            ]);
        }

        return $this->view()->title(__(':club – :name: fan tips and match history', ['club' => $club, 'name' => $name]));
    }

    /** Najbliższy mecz z tym rywalem przed pierwszym gwizdkiem. */
    public function next(): ?Matchday
    {
        return $this->slug === null ? null : RivalPages::all()->firstWhere('slug', $this->slug)['next'] ?? null;
    }
}; ?>

@php
    $club = (string) config('club.name', 'Lech Poznań');
    $clubShort = (string) config('club.short_name', 'Lech');
    $cta = auth()->check() ? [route('tips'), __('Make your tip')] : [route('register'), __('Join the game for free')];
    $card = 'rounded-2xl border border-ui-line bg-ui-surface';
    $eyebrow = 'text-xs font-bold uppercase tracking-wider text-ui-muted';
@endphp

<div class="flex w-full flex-col gap-6">
    @if ($slug === null)
        @php $rivals = \App\Support\RivalPages::all(); @endphp
        <x-page-banner :eyebrow="\App\Support\ClubText::game()" :title="__('Rivals of :club', ['club' => $club])"
            :subtitle="__('Every club :club played in the game: how the fans tipped, the results and the best tipsters against each rival.', ['club' => $clubShort])" />

        @if ($rivals->isEmpty())
            <p class="{{ $card }} p-5 text-sm text-ui-muted">{{ __('No matches in the game yet.') }}</p>
        @else
            <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ($rivals as $rival)
                    <li>
                        <a href="{{ route('rivals', ['slug' => $rival['slug']]) }}" wire:navigate
                            class="{{ $card }} group relative flex h-full flex-col gap-1 overflow-hidden p-4 transition hover:-translate-y-0.5 hover:shadow-sm">
                            @if ($stripe = \App\Models\Rival::stripe($rival['colors']))
                                <span class="absolute inset-x-0 top-0 h-1" style="{{ $stripe }}"></span>
                            @endif
                            <span class="font-semibold">{{ $rival['name'] }}</span>
                            <span class="text-sm text-ui-muted">
                                {{ trans_choice(':count match in the game|:count matches in the game', $rival['matches'], ['count' => $rival['matches']]) }}
                            </span>
                            <span class="mt-auto flex items-center justify-between gap-2 pt-2 text-sm">
                                @if ($rival['next'])
                                    <span class="font-semibold text-club">{{ __('Next match: :date', ['date' => $rival['next']->kickoff_at?->translatedFormat('j F')]) }}</span>
                                @else
                                    <span class="text-ui-muted">{{ __('Fan tips and results') }}</span>
                                @endif
                                <x-ui.icon name="arrow-right" variant="micro" class="size-4 shrink-0 text-ui-muted transition group-hover:translate-x-0.5" />
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    @else
        @php
            $name = (string) \App\Support\RivalPages::nameFor($slug);
            $colors = \App\Models\Rival::colorsFor($name);
            $matches = \App\Support\RivalPages::matches($slug);
            $next = $this->next();
            $record = \App\Support\RivalPages::record($matches);
            $played = $matches->filter(fn ($m) => \App\Support\RivalPages::isPlayed($m));
            $best = \App\Support\RivalPages::bestTipsters($matches);
            $others = \App\Support\RivalPages::all()->where('slug', '!=', $slug)->take(12);
        @endphp

        <x-page-banner :eyebrow="__('Rivals of :club', ['club' => $club])" :title="$club . ' – ' . $name"
            :subtitle="__('How the fans tip the matches against :name, the record of :club in the game and the best tipsters against this rival.', ['name' => $name, 'club' => $clubShort])">
            <div class="flex flex-wrap items-center gap-2 pt-2">
                <a href="{{ $cta[0] }}" wire:navigate class="rounded-full bg-white px-5 py-2.5 text-sm font-semibold text-lech-900 shadow-lg transition hover:-translate-y-0.5">{{ $cta[1] }}</a>
                <x-share-link class="text-white" :url="route('rivals', ['slug' => $slug])" :title="$club . ' – ' . $name" :text="__('How do the fans tip :fixture? Check it and make your tip.', ['fixture' => $next?->fixture ?? $club . ' – ' . $name])" />
            </div>
        </x-page-banner>

        {{-- Najbliższy mecz i typy kibiców --}}
        @if ($next)
            @php
                $myNextTip = auth()->check() ? \App\Models\Tip::where('matchday_id', $next->id)->where('user_id', auth()->id())->first() : null;
                // Moduł „Jak typują kibice” wyłączony: same procenty, jak przed 25.12.2026.
                $fanTipsOn = \App\Support\Modules::enabled(\App\Support\Modules::FAN_TIPS);
                $crowd = $fanTipsOn ? \App\Support\RivalPages::crowdFor($next, $myNextTip, \App\Support\Premium::isActive(auth()->user())) : \App\Support\RivalPages::crowd($next);
            @endphp
            <section class="{{ $card }} p-5" aria-labelledby="rival-next">
                <p class="{{ $eyebrow }}">{{ __('Next match') }}</p>
                <h2 id="rival-next" class="mt-1 font-display text-xl font-bold">{{ $next->fixture }}</h2>
                <p class="text-sm text-ui-muted">
                    {{ __('Matchday :number', ['number' => $next->number]) }}
                    @if ($next->competitionLabel())
                        · {{ $next->competitionLabel() }}
                    @endif
                    · <time datetime="{{ $next->kickoff_at?->toIso8601String() }}">{{ $next->kickoff_at?->translatedFormat('l j F, H:i') }}</time>
                </p>
                <div class="mt-4">
                    @include('partials.rival-crowd', ['crowd' => $crowd, 'name' => $name, 'colors' => $colors, 'clubShort' => $clubShort, 'home' => (bool) $next->is_home])
                </div>
                <div class="mt-4 flex flex-wrap items-center gap-2">
                    <a href="{{ $cta[0] }}" wire:navigate class="inline-flex rounded-full bg-club px-4 py-2 text-sm font-semibold text-club-ink">{{ $cta[1] }}</a>
                    @if ($fanTipsOn)
                        @include('partials.crowd-graphic-link', ['matchday' => $next])
                    @endif
                </div>
            </section>
        @endif

        {{-- Bilans w grze --}}
        <section class="space-y-3" aria-labelledby="rival-record">
            <h2 id="rival-record" class="font-display text-xl font-bold">{{ __(':club against :name in the game', ['club' => $clubShort, 'name' => $name]) }}</h2>
            <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach ([[__('Won matches'), $record['won']], [__('Drawn matches'), $record['drawn']], [__('Lost matches'), $record['lost']], [__('Goals'), $record['for'] . ':' . $record['against']]] as [$label, $value])
                    <div class="{{ $card }} p-4">
                        <dt class="text-sm text-ui-muted">{{ $label }}</dt>
                        <dd class="font-display text-2xl font-bold tabular-nums">{{ $value }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>

        {{-- Historia meczów z typami kibiców --}}
        <section class="space-y-3" aria-labelledby="rival-history">
            <h2 id="rival-history" class="font-display text-xl font-bold">{{ __('Matches and fan tips') }}</h2>
            @if ($played->isEmpty())
                <p class="{{ $card }} p-5 text-sm text-ui-muted">{{ __('No match against this rival has been played in the game yet.') }}</p>
            @else
                <ol class="{{ $card }} divide-y divide-ui-line">
                    @foreach ($played as $match)
                        @php $matchCrowd = \App\Support\RivalPages::crowd($match); @endphp
                        <li class="flex flex-col gap-2 p-4 sm:flex-row sm:items-center sm:gap-4">
                            <div class="min-w-0 flex-1">
                                <p class="font-semibold">{{ $match->fixture }} <span class="font-display tabular-nums">{{ $match->scoreLine() }}</span></p>
                                <p class="text-xs text-ui-muted">
                                    {{ $match->season?->title }} · {{ __('Matchday :number', ['number' => $match->number]) }}
                                    · <time datetime="{{ $match->kickoff_at?->toDateString() }}">{{ $match->kickoff_at?->translatedFormat('j F Y') }}</time>
                                </p>
                            </div>
                            <div class="text-sm sm:w-72 sm:shrink-0">
                                @include('partials.rival-crowd', ['crowd' => $matchCrowd, 'name' => $name, 'colors' => $colors, 'clubShort' => $clubShort, 'compact' => true, 'home' => (bool) $match->is_home])
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>

        {{-- Najlepsi typerzy na tego rywala --}}
        @if ($best !== [])
            <section class="space-y-3" aria-labelledby="rival-best">
                <h2 id="rival-best" class="font-display text-xl font-bold">{{ __('Best tipsters against :name', ['name' => $name]) }}</h2>
                <ol class="{{ $card }} divide-y divide-ui-line">
                    @foreach ($best as $i => $row)
                        <li class="flex items-center gap-3 px-4 py-2.5">
                            <span class="grid size-7 shrink-0 place-items-center rounded-full bg-ui-raised text-xs font-bold tabular-nums">{{ $i + 1 }}</span>
                            <a href="{{ route('team.show', $row['user']) }}" wire:navigate class="min-w-0 flex-1 truncate font-medium hover:underline">{{ $row['user']->team_name }}</a>
                            @if ($row['exact'] > 0)
                                <span class="shrink-0 text-xs text-ui-muted">{{ trans_choice(':count exact|:count exact', $row['exact'], ['count' => $row['exact']]) }}</span>
                            @endif
                            <span class="w-14 shrink-0 text-right font-display font-bold tabular-nums">{{ trans_choice(':count pt|:count pts', $row['points'], ['count' => $row['points']]) }}</span>
                        </li>
                    @endforeach
                </ol>
                <p class="text-xs text-ui-muted">{{ __('Points for the tip only (outcome, goal difference, exact score) from all matches against this rival in the game.') }}</p>
            </section>
        @endif

        {{-- Inni rywale --}}
        @if ($others->isNotEmpty())
            <nav class="space-y-2" aria-label="{{ __('Other rivals') }}">
                <h2 class="{{ $eyebrow }}">{{ __('Other rivals') }}</h2>
                <ul class="flex flex-wrap gap-2">
                    @foreach ($others as $other)
                        <li><a href="{{ route('rivals', ['slug' => $other['slug']]) }}" wire:navigate class="inline-flex rounded-full border border-ui-line bg-ui-surface px-3 py-1.5 text-sm font-medium transition hover:bg-ui-raised">{{ $other['name'] }}</a></li>
                    @endforeach
                    <li><a href="{{ route('rivals') }}" wire:navigate class="inline-flex rounded-full px-3 py-1.5 text-sm font-semibold text-club hover:underline">{{ __('All rivals') }}</a></li>
                </ul>
            </nav>
        @endif
    @endif
</div>
