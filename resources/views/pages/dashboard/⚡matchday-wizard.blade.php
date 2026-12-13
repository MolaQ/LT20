<?php

use App\Actions\Results\SaveMatchdayResult;
use App\Enums\Permission;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\Tip;
use App\Support\MatchdayWizard;
use App\Support\Questions;
use App\Support\RecalcProgress;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Kreator kolejki (przebudowa 2.0): jedna strona prowadzi admina krok po kroku przez kolejkę:
 * rywal i termin, pytania, typowanie, wynik z protokołem, odpowiedzi na pytania, przeliczenie (w tle z paskiem).
 * Kroki prowadzą do istniejących stron, a przeliczenie można uruchomić od razu tutaj. Stan kroków: MatchdayWizard.
 */
new class extends Component {
    #[Url(as: 'kolejka', except: 0)]
    public int $number = 0;

    public bool $recalcRunning = false;

    public function mount(): void
    {
        if (!$this->matchdays->firstWhere('number', $this->number)) {
            $this->number = MatchdayWizard::pick($this->matchdays)?->number ?? 0;
        }
    }

    public function render(): View
    {
        return $this->view()->title(__('Matchday wizard'));
    }

    #[Computed]
    public function season(): ?Season
    {
        return Season::current();
    }

    #[Computed]
    public function matchdays()
    {
        return $this->season ? Matchday::where('season_id', $this->season->id)->orderBy('number')->get() : collect();
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        return $this->matchdays->firstWhere('number', $this->number);
    }

    #[Computed]
    public function steps(): array
    {
        if (!$this->matchday) {
            return [];
        }

        return MatchdayWizard::steps($this->matchday, Questions::for($this->matchday), $this->tipCount);
    }

    /** Liczba typów oddanych w wybranej kolejce (do kroku „typy” i do banera). */
    #[Computed]
    public function tipCount(): int
    {
        return $this->matchday ? Tip::where('matchday_id', $this->matchday->id)->count() : 0;
    }

    #[Computed]
    public function recalcProgress(): ?array
    {
        return $this->matchday ? RecalcProgress::get($this->matchday->id) : null;
    }

    public function choose(int $number): void
    {
        $this->number = $number;
        $this->recalcRunning = false;
        unset($this->matchday, $this->steps, $this->recalcProgress);
    }

    public function recalculate(): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);

        if (!$this->matchday) {
            return;
        }

        try {
            SaveMatchdayResult::ensureEditable($this->matchday);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());

            return;
        }

        $this->recalcRunning = true;
        RecalcProgress::start($this->matchday->id);
        $this->checkRecalc();
    }

    /** Przycisk „Przelicz teraz (bez kolejki)”: zadanie za długo czeka w kolejce, bo worker albo cron nie działa. */
    public function recalculateNow(): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);

        if (!$this->matchday || !RecalcProgress::stalled($this->matchday->id)) {
            return;
        }

        $this->recalcRunning = true;
        RecalcProgress::runNow($this->matchday->id);
        $this->checkRecalc();
    }

    /** Odpytywane (wire:poll), dopóki przeliczenie trwa. */
    public function checkRecalc(): void
    {
        unset($this->recalcProgress);
        $progress = $this->recalcProgress;

        if (!$this->recalcRunning || !$progress || !in_array($progress['status'], ['done', 'failed'], true)) {
            return;
        }

        $this->recalcRunning = false;
        RecalcProgress::forget($this->matchday->id);
        unset($this->matchdays, $this->matchday, $this->steps, $this->recalcProgress);
        $this->dispatch('ui-toast', variant: $progress['status'] === 'done' ? 'success' : 'danger', text: $progress['message']);
    }

    /** Publikacja szkicu kolejki: gracze ją widzą i mogą typować. */
    public function publish(): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);

        if (!$this->matchday || !$this->matchday->isFilled() || $this->matchday->status === \App\Enums\MatchdayStatus::Played) {
            return;
        }

        $this->matchday->publish();
        unset($this->matchdays, $this->matchday, $this->steps);
        $this->dispatch('ui-toast', variant: 'success', text: __('Matchday :number is published, tipping is open.', ['number' => $this->number]));
    }

    /** Opis i przycisk kroku. */
    public function stepInfo(string $key): array
    {
        $md = $this->matchday;

        return match ($key) {
            'match' => [__('Opponent and kick-off'), __('Assign a Lech match to the matchday.'), __('Open matchdays'), route('dashboard.matchdays')],
            'questions' => [__('Questions'), __('Click up to 5 questions from the bank. You can skip this step.'), __('Pick questions'), route('dashboard.questions', ['kolejka' => $md?->number])],
            'publish' => [__('Publication'), __('Until you publish it, the matchday is a draft: players do not see it and cannot tip. Publish once the questions are ready.'), null, null],
            'tips' => [__('Tipping'), __('Players tip until kick-off. Here you see how many have tipped.'), __('Tips overview'), route('dashboard.tips', ['season' => $md?->season_id, 'matchday' => $md?->number])],
            'result' => [__('Result and match report'), __('Enter the score, the line-up and the events of the match.'), __('Open the report'), route('dashboard.results', ['season' => $md?->season_id, 'matchday' => $md?->number])],
            'answers' => [__('Question answers'), __('Mark the right answer to each question after the match.'), __('Settle questions'), route('dashboard.questions', ['kolejka' => $md?->number])],
            'recalc' => [__('Recalculation'), __('Counts points, league tables and the next rounds.'), null, null],
        };
    }
}; ?>

@php
    $done = collect($this->steps)->where('state', 'done')->count();
    $total = count($this->steps);
@endphp

<div class="mx-auto flex w-full max-w-3xl flex-col gap-5">
    <x-admin-hero :title="__('Matchday wizard')" :subtitle="__('Everything a matchday needs, step by step. Click the step to do it.')" icon="sparkles"
        :eyebrow="$this->matchday ? __('Matchday :number', ['number' => $this->matchday->number]).' · '.$this->matchday->fixture : null">
        @if ($this->matchday)
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                <x-admin-hero-stat :value="$done.'/'.$total" :label="__('Steps done')" :percent="$total ? round($done / $total * 100) : 0" :tone="$total && $done === $total ? 'good' : null" />
                <x-admin-hero-stat :value="$this->tipCount" :label="__('Tips')" />
                <x-admin-hero-stat class="col-span-2 sm:col-span-1" :value="$this->matchday->kickoff_at ? $this->matchday->kickoff_at->translatedFormat('j M, H:i') : '–'" :label="__('Kickoff')" />
            </div>
        @endif
    </x-admin-hero>

    @if ($this->matchdays->isEmpty())
        <x-ui.callout icon="information-circle">{{ __('No matchdays yet.') }}</x-ui.callout>
    @else
        <div class="flex gap-2 overflow-x-auto pb-1">
            @foreach ($this->matchdays as $option)
                <button type="button" wire:click="choose({{ $option->number }})" wire:key="wmd-{{ $option->id }}"
                    class="{{ $option->number === $number ? 'bg-club text-club-ink' : 'bg-ui-raised' }} shrink-0 rounded-xl px-3 py-2 text-sm font-semibold">
                    {{ $option->number }}
                    @if ($option->status === \App\Enums\MatchdayStatus::Played)
                        <span class="ms-0.5 text-green-500">✓</span>
                    @elseif ($option->isUpcoming())
                        <span class="ms-1 inline-block size-2 rounded-full bg-green-500"></span>
                    @endif
                </button>
            @endforeach
        </div>

        <ol class="flex flex-col gap-3">
            @foreach ($this->steps as $i => $step)
                @php
                    [$title, $help, $action, $href] = $this->stepInfo($step['key']);
                @endphp
                <li wire:key="ws-{{ $step['key'] }}" @class([
                    'flex gap-3 rounded-2xl border p-4 transition',
                    'border-lech-600 bg-ui-raised shadow-sm ' => $step['state'] === 'current',
                    'border-ui-line' => $step['state'] !== 'current',
                    'opacity-70' => $step['state'] === 'todo',
                ])>
                    <span @class([
                        'grid size-9 shrink-0 place-items-center rounded-full text-base font-extrabold',
                        'bg-green-600 text-white' => $step['state'] === 'done',
                        'bg-club text-club-ink' => $step['state'] === 'current',
                        'bg-ui-line text-ui-muted' => in_array($step['state'], ['todo', 'optional'], true),
                    ])>{{ $step['state'] === 'done' ? '✓' : $i + 1 }}</span>

                    <div class="min-w-0 flex-1 space-y-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-bold">{{ $title }}</span>
                            <span class="rounded-full bg-ui-raised px-2 py-0.5 text-xs font-semibold ">{{ $step['note'] }}</span>
                            @if ($step['state'] === 'optional')
                                <span class="text-xs text-ui-muted">{{ __('optional') }}</span>
                            @endif
                        </div>
                        <p class="text-sm text-ui-muted">{{ $help }}</p>

                        @if ($step['key'] === 'recalc')
                            @if ($recalcRunning && $this->recalcProgress)
                                <div wire:poll.750ms="checkRecalc" class="space-y-1">
                                    <div class="h-3 overflow-hidden rounded-full bg-ui-line">
                                        <div class="h-full rounded-full bg-lech-600 transition-all duration-500" style="width: {{ $this->recalcProgress['percent'] }}%"></div>
                                    </div>
                                    <p class="text-xs text-ui-muted">{{ $this->recalcProgress['label'] }} · {{ $this->recalcProgress['percent'] }}%</p>
                                    @if (\App\Support\RecalcProgress::stalled($this->matchday->id))
                                        <p class="text-xs text-ui-muted">{{ __('The queue is not responding. You can recalculate right away, it may take a minute.') }}</p>
                                        <x-ui.btn size="sm" variant="primary" icon="bolt" wire:click="recalculateNow" wire:loading.attr="disabled" wire:target="recalculateNow">
                                            {{ __('Recalculate now (without the queue)') }}
                                        </x-ui.btn>
                                    @endif
                                </div>
                            @elseif ($this->matchday?->lech_goals !== null)
                                @can(\App\Enums\Permission::SeasonEdit->value)
                                    <x-ui.btn wire:click="recalculate" variant="{{ $step['state'] === 'current' ? 'primary' : 'filled' }}" icon="arrow-path">
                                        {{ $step['state'] === 'done' ? __('Recalculate again') : __('Recalculate now') }}
                                    </x-ui.btn>
                                @endcan
                            @endif
                        @elseif ($step['key'] === 'publish')
                            @if ($this->matchday?->is_draft && $this->matchday->isFilled() && $step['state'] !== 'done')
                                @can(\App\Enums\Permission::SeasonEdit->value)
                                    <x-ui.btn wire:click="publish" wire:confirm="{{ __('Publish matchday :number? Players will see it and tipping opens.', ['number' => $number]) }}"
                                        variant="{{ $step['state'] === 'current' ? 'primary' : 'filled' }}" size="sm" icon="megaphone">{{ __('Publish') }}</x-ui.btn>
                                @endcan
                            @endif
                        @elseif ($href)
                            <x-ui.btn :href="$href" wire:navigate size="sm" variant="{{ $step['state'] === 'current' ? 'primary' : 'filled' }}" icon-trailing="arrow-right">
                                {{ $action }}
                            </x-ui.btn>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>

        @if (collect($this->steps)->every(fn ($s) => in_array($s['state'], ['done', 'optional'], true)))
            <x-ui.callout icon="check-circle" variant="success">{{ __('Matchday :number is complete.', ['number' => $number]) }}</x-ui.callout>
        @endif
    @endif
</div>
