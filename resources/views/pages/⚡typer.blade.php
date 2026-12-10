<?php

use App\Enums\MatchdayStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Support\Seo;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Strona opisowa pod wyszukiwarki (03.12.2026): „Typer Lecha Poznań” w jednym miejscu, czyli czym jest gra,
 * jak się w nią gra, za co są punkty i jakie są rozgrywki. Liczby serwisu i najbliższy mecz są na żywo,
 * a szczegóły prowadzą do poradnika, zasad i FAQ. Dane strukturalne: WebPage z opisem gry.
 */
new #[Layout('layouts::public')] class extends Component {
    public function render(): View
    {
        Seo::description(__('Lech Poznań predictor: a free game for Kolejorz fans. Tip the score of every Lech match, pick your squad of Lech players and play in leagues and cups.'));

        return $this->view()->title(__('Lech Poznań predictor: how to play'));
    }

    public function nextMatch(): ?Matchday
    {
        $season = Season::current();

        return $season ? Matchday::where('season_id', $season->id)
            ->where('status', MatchdayStatus::Planned->value)
            ->where('is_draft', false)
            ->whereNotNull('kickoff_at')
            ->where('kickoff_at', '>', now())
            ->orderBy('kickoff_at')
            ->first() : null;
    }
}; ?>

@php
    $next = $this->nextMatch();
    $numbers = \App\Support\HomeStats::numbers();
    $cta = auth()->check() ? [route('tips'), __('Make your tip')] : [route('register'), __('Join the game for free')];
    $steps = [
        ['pencil-square', __('Tip the score'), __('Before every Lech Poznań match you tip its score after 90 minutes. You can change it until kick-off, and one tip counts in all your competitions.')],
        ['users', __('Pick your squad'), __('From the real Lech squad you pick the players for your team. Their goals and assists add attack, a clean sheet adds defence.')],
        ['question-mark-circle', __('Answer the questions'), __('Every competition has short yes/no questions about the match. A correct answer adds attack or defence to your team, you choose which.')],
    ];
    $competitions = [
        [__('Leagues'), __('10 leagues from Ekstraklasa to C klasa, plus Liga podwórkowa for new teams. Promotion and relegation after every season.')],
        [__('Puchar Polski'), __('A knockout bracket of 9 rounds. One bad matchday and you are out.')],
        [__('European cups'), __('Liga Mistrzów, Europy and Konferencji for the best teams of the previous season.')],
        [__('Liga Legend'), __('Every team run by a person plays. Two losses in one matchday knock you out.')],
        [__('Individual awards'), __('Season MVP, Golden Ball, Golden Boot and Golden Gloves, with points for the Hall of Fame.')],
    ];
    $why = [
        __('Free: tipping is always free, premium only adds extras.'),
        __('A few minutes per matchday, straight from your phone.'),
        __('Reminders before kick-off, so you never miss a matchday.'),
        __('Duels with real people and bots, every matchday a new rival.'),
        __('Trophies, badges and a Hall of Fame that remembers every season.'),
    ];
@endphp

<div class="flex w-full flex-col gap-8">
    <x-page-banner :eyebrow="__('Free game for fans')" :title="__('Lech Poznań predictor')"
        :subtitle="__('#LechTYPER is an unofficial predictor game for Kolejorz fans. Tip the score of every Lech Poznań match, pick your squad and fight for promotion, cups and trophies with other fans.')">
        <div class="flex flex-wrap gap-2 pt-2">
            <a href="{{ $cta[0] }}" wire:navigate class="rounded-full bg-white px-5 py-2.5 text-sm font-semibold text-lech-900 shadow-lg transition hover:-translate-y-0.5">{{ $cta[1] }}</a>
            <a href="{{ route('howto') }}" wire:navigate class="rounded-full bg-white/10 px-5 py-2.5 text-sm font-semibold transition hover:bg-white/20">{{ __('Guide for beginners') }}</a>
        </div>
    </x-page-banner>

    {{-- Liczby serwisu i najbliższy mecz --}}
    <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" aria-label="{{ __('LechTYPER in numbers') }}">
        @foreach ($numbers as $number)
            <div class="rounded-2xl border border-ui-line bg-ui-surface p-4">
                <p class="font-display text-2xl font-bold tabular-nums">{{ number_format($number['value'], 0, ',', ' ') }}</p>
                <p class="text-sm text-ui-muted">{{ $number['label'] }}</p>
            </div>
        @endforeach
    </section>

    @if ($next)
        <section class="rounded-2xl border border-ui-line bg-ui-surface p-5">
            <p class="text-xs font-bold uppercase tracking-wider text-ui-muted">{{ __('Next match to tip') }}</p>
            <h2 class="mt-1 font-display text-xl font-bold">{{ $next->fixture }}</h2>
            <p class="text-sm text-ui-muted">
                {{ __('Matchday :number', ['number' => $next->number]) }}
                @if ($next->competitionLabel())
                    · {{ $next->competitionLabel() }}
                @endif
                · <time datetime="{{ $next->kickoff_at?->toIso8601String() }}">{{ $next->kickoff_at?->translatedFormat('l j F, H:i') }}</time>
            </p>
            <a href="{{ $cta[0] }}" wire:navigate class="mt-3 inline-flex rounded-full bg-club px-4 py-2 text-sm font-semibold text-club-ink">{{ $cta[1] }}</a>
        </section>
    @endif

    {{-- Jak grać --}}
    <section class="space-y-4">
        <h2 class="font-display text-2xl font-bold">{{ __('How does the Lech predictor work?') }}</h2>
        <div class="grid gap-3 lg:grid-cols-3">
            @foreach ($steps as $i => [$icon, $title, $text])
                <div class="rounded-2xl border border-ui-line bg-ui-surface p-5">
                    <span class="grid size-9 place-items-center rounded-xl bg-club font-display text-lg font-bold text-club-ink">{{ $i + 1 }}</span>
                    <h3 class="mt-3 font-semibold">{{ $title }}</h3>
                    <p class="mt-1 text-sm text-ui-muted">{{ $text }}</p>
                </div>
            @endforeach
        </div>
        <p class="text-sm">{!! __('Everything step by step, with examples, is in the :guide.', ['guide' => '<a href="'.e(route('howto')).'" wire:navigate class="font-semibold text-club hover:underline">'.e(__('guide for beginners')).'</a>']) !!}</p>
    </section>

    {{-- Punkty --}}
    <section class="space-y-3">
        <h2 class="font-display text-2xl font-bold">{{ __('Points for the tip') }}</h2>
        <p>{{ __('1 point for the outcome, 1 for the goal difference and 1 for the exact score, up to 3 points. No tip means 0 points.') }}</p>
        <p>{{ __('Your score in a duel is the points for the tip plus the attack of your Lech players, minus the defence of your rival. So the same tip can win one duel and lose another.') }}</p>
    </section>

    {{-- Rozgrywki --}}
    <section class="space-y-4">
        <h2 class="font-display text-2xl font-bold">{{ __('Competitions in the predictor') }}</h2>
        <dl class="grid gap-3 sm:grid-cols-2">
            @foreach ($competitions as [$name, $text])
                <div class="rounded-2xl border border-ui-line bg-ui-surface p-4">
                    <dt class="font-semibold">{{ $name }}</dt>
                    <dd class="mt-1 text-sm text-ui-muted">{{ $text }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="text-sm">
            <a href="{{ route('results') }}" wire:navigate class="font-semibold text-club hover:underline">{{ __('Results and tables') }}</a> ·
            @if (\App\Support\Modules::enabled(\App\Support\Modules::HALL_OF_FAME))
                <a href="{{ route('hall-of-fame') }}" wire:navigate class="font-semibold text-club hover:underline">{{ __('Hall of Fame') }}</a> ·
            @endif
            <a href="{{ route('history') }}" wire:navigate class="font-semibold text-club hover:underline">{{ __('History and records') }}</a>
        </p>
    </section>

    {{-- Dlaczego warto --}}
    <section class="space-y-3">
        <h2 class="font-display text-2xl font-bold">{{ __('Why play #LechTYPER?') }}</h2>
        <ul class="space-y-2">
            @foreach ($why as $line)
                <li class="flex gap-2"><x-ui.icon name="check" variant="micro" class="mt-1 size-4 shrink-0 text-club" />{{ $line }}</li>
            @endforeach
        </ul>
        <p class="text-sm">
            <a href="{{ route('rules') }}" wire:navigate class="font-semibold text-club hover:underline">{{ __('Rules of the game') }}</a> ·
            <a href="{{ route('faq') }}" wire:navigate class="font-semibold text-club hover:underline">{{ __('FAQ') }}</a>
        </p>
    </section>

    <section class="rounded-2xl bg-club p-6 text-club-ink">
        <h2 class="font-display text-2xl font-bold">{{ __('Ready for the next matchday?') }}</h2>
        <p class="mt-1">{{ __('Sign up in a minute and give your first tip before kick-off.') }}</p>
        <a href="{{ $cta[0] }}" wire:navigate class="mt-4 inline-flex rounded-full bg-white px-5 py-2.5 text-sm font-semibold text-lech-900 shadow">{{ $cta[1] }}</a>
    </section>
</div>
