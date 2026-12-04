<?php

use App\Models\Fixture;
use App\Support\LiveScore;
use App\Support\LiveTeam;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * „Moja drużyna gra” (03.12.2026, App\Support\LiveTeam): wszystkie pojedynki zespołu gracza w kolejce, po panelu na
 * rozgrywki. W trakcie meczu co 20 sekund sprawdzamy numer wersji kolejki i przeładowujemy dane dopiero po zmianie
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

<div class="mx-auto flex w-full max-w-3xl flex-col gap-3.5" @if ($this->data['live'] ?? false) wire:poll.20s="livePing" @endif>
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
            $upcoming = $data['upcoming'] ?? null;
        @endphp
        <x-page-banner :eyebrow="($data['live'] ? '● '.__('LIVE').' · '.\App\Support\LiveScore::phaseLabel($data['snapshot']['phase']) : __('Matchday :n', ['n' => $data['matchday']->number])).($data['eyebrow'] ? ' · '.$data['eyebrow'] : '')"
            :title="$data['title']"
            :subtitle="$played ? $data['matchday']->fixture.' '.$data['matchday']->orderScore($lech, $opponent) : $data['matchday']->fixture" />

        {{-- Przed gwizdkiem najbliższej kolejki: szanse przed meczem (App\Support\PreMatch) --}}
        @if ($upcoming && $upcoming['panels'] !== [])
            <x-ui.section-title>{{ __('Before the match: :fixture, :date', ['fixture' => $upcoming['matchday']->fixture, 'date' => $upcoming['matchday']->kickoff_at?->format('d.m H:i')]) }}</x-ui.section-title>
            @foreach ($upcoming['panels'] as $pre)
                @include('partials.pre-match-panel', ['panel' => $pre])
            @endforeach
            @if ($played && $data['panels'] !== [])
                <x-ui.section-title>{{ __('Last matchday') }}</x-ui.section-title>
            @endif
        @endif

        @if ($data['panels'] === [] && !$this->fixture && $played)
            <x-ui.card>{{ __('Your team has no game in this matchday.') }}</x-ui.card>
        @endif

        @php
            // Przed kolejną kolejką ostatnia pokazuje same wyniki w barwach rozgrywek; szczegóły po kliknięciu (okno meczu).
            $brief = $upcoming && !$data['live'] && $this->fixture === null;
        @endphp
        @if ($brief)
            @if ($data['panels'] !== [])
                <div class="space-y-1.5">
                    @foreach ($data['panels'] as $panel)
                        @php
                            $fx = $panel['fixture'];
                            [$h, $a] = [(int) $fx['home']['now'], (int) $fx['away']['now']];
                            $winner = $fx['winner'] ?? ($h > $a ? 'home' : ($a > $h ? 'away' : null));
                            $url = str_starts_with($panel['key'], 'f') ? route('live-duel', ['fixture' => (int) substr($panel['key'], 1)]) : null;
                            $tag = $url ? 'a' : 'div';
                        @endphp
                        <{{ $tag }} @if ($url) href="{{ $url }}" wire:navigate @endif
                            class="{{ $panel['trophy'] ? 'comp-chip' : 'border border-ui-line bg-ui-surface' }} {{ $panel['trophy'] && \App\Support\CompetitionColors::dashed($panel['trophy']) ? 'comp-dashed' : '' }} flex items-center gap-3 rounded-2xl px-3 py-2 {{ $url ? 'transition hover:brightness-110' : '' }}"
                            @if ($panel['trophy']) style="{{ \App\Support\CompetitionColors::style($panel['trophy']) }}" @endif>
                            <span class="w-24 shrink-0 truncate text-[11px] font-semibold uppercase tracking-wide opacity-90 sm:w-32">{{ $panel['competition'] }}</span>
                            <span class="min-w-0 flex-1 truncate text-right font-semibold {{ $winner === 'home' ? '' : 'opacity-75' }}" style="color: var(--c-ink, inherit)">{{ $panel['home']['name'] }}</span>
                            <span class="shrink-0 rounded-lg bg-black/25 px-2 py-0.5 font-display text-lg font-bold tabular-nums text-white">{{ $h }}:{{ $a }}</span>
                            <span class="min-w-0 flex-1 truncate font-semibold {{ $winner === 'away' ? '' : 'opacity-75' }}" style="color: var(--c-ink, inherit)">{{ $panel['away']['name'] }}</span>
                        </{{ $tag }}>
                    @endforeach
                </div>
            @endif
        @else
            @foreach ($data['panels'] as $panel)
                @include('partials.live-team-panel', ['panel' => $panel, 'live' => $data['live'], 'ended' => !$data['live'] || ($data['snapshot']['phase'] ?? '') === 'full_time', 'open' => $loop->first || $this->fixture !== null, 'lech' => [$lech, $opponent], 'lechHome' => (bool) $data['matchday']->is_home])
            @endforeach
        @endif

        @if (!$brief)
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
