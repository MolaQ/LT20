<?php

use App\Models\Fixture;
use App\Support\LiveScore;
use App\Support\LiveTeam;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * „Moja drużyna gra” (03.12.2026, App\Support\LiveTeam): wszystkie pojedynki zespołu gracza w kolejce jako tablica
 * kafelków (partials/live-board, 04.12.2026); jeden pojedynek z okna na stronie wyników ($fixture) w pełnym panelu. W trakcie meczu co 20 sekund sprawdzamy numer wersji kolejki i przeładowujemy dane dopiero po zmianie
 * w protokole albo w pytaniach (jak strona wyników). Po przeliczeniu: wyniki końcowe ostatniej kolejki.
 */
new #[Layout('layouts::shell')] class extends Component {
    /** Jeden wybrany pojedynek (z okna pojedynku na stronie wyników) zamiast wszystkich meczów mojej drużyny. */
    public ?int $fixture = null;

    public int $liveVersion = 0;

    public function mount(?int $fixture = null): void
    {
        $this->fixture = $fixture;
        if ($fixture === null && !auth()->check()) {
            $this->redirectRoute('login');
        }
    }

    public string $livePhase = '';

    public function render(): View
    {
        return $this->view()->title($this->data ? $this->data['title'] : __('My games'));
    }

    /** @return array<string, mixed>|null */
    #[Computed]
    public function data(): ?array
    {
        if ($this->fixture !== null) {
            $model = Fixture::find($this->fixture);
            $view = $model ? LiveTeam::fixtureView($model, auth()->user()) : null;
            if ($view === null) {
                return null;
            }
            $panel = $view['panel'] + ['competition' => ''];

            return $view + [
                'panels' => [$panel],
                'title' => $panel['home']['name'].' – '.$panel['away']['name'],
                'eyebrow' => $panel['competition'],
            ];
        }
        $view = auth()->user() ? LiveTeam::view(auth()->user()) : null;
        if ($view === null) {
            return null;
        }

        return $view + [
            'title' => $view['live'] ? __(':team is playing', ['team' => $view['team']]) : __(':team: recent games', ['team' => $view['team']]),
            'eyebrow' => null,
        ];
    }

    /** Co 20 sekund (gdy strona jest widoczna): przeładowanie tylko wtedy, gdy admin coś zmienił. */
    public function livePing(): void
    {
        $matchday = $this->data['matchday'] ?? null;
        $version = $matchday ? LiveScore::version($matchday) : 0;
        // Etap i pięciominutowy odcinek zegara: szanse zmieniają się też z upływem czasu.
        $phase = $matchday ? LiveScore::phase($matchday).'.'.intdiv(now()->getTimestamp(), 300) : '';
        if ($version === $this->liveVersion && $phase === $this->livePhase) {
            $this->skipRender();

            return;
        }
        $this->liveVersion = $version;
        $this->livePhase = $phase;
        unset($this->data);
    }
}; ?>

<div @class(["mx-auto flex w-full flex-col gap-3.5", "max-w-3xl" => $this->fixture !== null, "max-w-6xl" => $this->fixture === null]) @if ($this->data['live'] ?? false) x-data="liveWatch" @endif>
    @php
        $data = $this->data;
    @endphp
    @if (!$data)
        <x-page-banner :title="__('My games')" />
        <x-ui.card>{{ $this->fixture ? __('This duel has no live view yet.') : __('Your team has no games in this season yet.') }}</x-ui.card>
    @else
        @php
            [$lech, $opponent] = $data['live'] ? $data['snapshot']['score'] : [(int) $data['matchday']->lech_goals, (int) $data['matchday']->opponent_goals];
            $played = $data['live'] || $data['matchday']->status === \App\Enums\MatchdayStatus::Played;
        @endphp
        @if ($this->fixture === null)
            {{-- Tablica: kafelek meczu Lecha ze zmianami i kafelki pojedynków (partials/live-board) --}}
            <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                <h1 class="font-display text-xl font-bold">{{ $data['title'] }}</h1>
                <p class="text-xs text-ui-muted">{{ __('Matchday :n', ['n' => $data['matchday']->number]) }} · {{ $data['matchday']->fixture }}
                    @if ($data['live'] && \App\Support\Modules::enabled(\App\Support\Modules::LIVE_STUDIO))
                        · <a href="{{ route('live-studio') }}" wire:navigate class="font-semibold text-club hover:underline">{{ __('Open the live studio') }} →</a>
                    @endif
                </p>
            </div>
            @if ($data['panels'] === [])
                <x-ui.card>{{ $played ? __('Your team has no game in this matchday.') : __('Your games show up here from kick-off.') }}</x-ui.card>
            @else
                @include('partials.live-board', ['data' => $data, 'lech' => [$lech, $opponent], 'live' => $data['live'], 'ended' => !$data['live'] || ($data['snapshot']['phase'] ?? '') === 'full_time'])
                {{-- Moja kolejka (09.12.2026): grafika do udostępnienia po przeliczeniu kolejki --}}
                @if (!$data['live'] && $played)
                    <x-ui.card class="space-y-3">
                        <div class="text-center">
                            <x-ui.heading size="lg">{{ __('Share your matchday') }}</x-ui.heading>
                            <x-ui.text class="text-sm">{{ __('An image for a story with all your results. Every share invites your friends to the game.') }}</x-ui.text>
                        </div>
                        <x-my-matchday-story :matchday="$data['matchday']" :team="$data['team']" :panels="$data['panels']" />
                    </x-ui.card>
                @endif
            @endif
        @else
            <x-page-banner :eyebrow="($data['live'] ? '● '.__('LIVE').' · '.\App\Support\LiveScore::phaseLabel($data['snapshot']['phase']) : __('Matchday :n', ['n' => $data['matchday']->number])).($data['eyebrow'] ? ' · '.$data['eyebrow'] : '')"
                :title="$data['title']"
                :subtitle="$played ? $data['matchday']->fixture.' '.$data['matchday']->orderScore($lech, $opponent) : $data['matchday']->fixture" />

            @foreach ($data['panels'] as $panel)
                @include('partials.live-team-panel', ['panel' => $panel, 'live' => $data['live'], 'ended' => !$data['live'] || ($data['snapshot']['phase'] ?? '') === 'full_time', 'open' => true, 'lech' => [$lech, $opponent], 'lechHome' => (bool) $data['matchday']->is_home])
            @endforeach

            <x-ui.card class="space-y-2">
                <div class="flex flex-wrap gap-1.5 text-xs font-semibold">
                    <span class="rounded-lg bg-good px-2 py-0.5 text-white">{{ __('certain') }}</span>
                    @if ($data['live'])
                        <span class="live-dash rounded-lg bg-good-soft px-2 py-0.5 text-good">{{ __('for now: the score may still change it') }}</span>
                        <span class="live-open rounded-lg bg-lech-50 px-2 py-0.5 text-club dark:bg-lech-950/40">{{ __('a chance: what can still happen') }}</span>
                    @endif
                    <span class="rounded-lg bg-bad-soft px-2 py-0.5 text-bad">{{ __('a miss') }}</span>
                    <span class="rounded-lg bg-ui-raised px-2 py-0.5 text-ui-muted">{{ __('certainly nothing') }}</span>
                </div>
                <x-ui.text size="sm">{{ __('Goals = your attack (tip + goals and assists of your players + attack questions) minus the rival\'s defence (clean sheets + defence questions). One miss wipes all questions of its side, players still count.') }}</x-ui.text>
            </x-ui.card>
        @endif
    @endif
</div>
