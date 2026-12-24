<?php

use App\Actions\Results\SaveMatchdayResult;
use App\Enums\MatchdayStatus;
use App\Models\Matchday;
use App\Models\Season;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Wyniki kolejek (regulamin, punkt 11): wybór sezonu i kolejki, a pod spodem wynik i raport meczu Lecha
 * (pages::dashboard.match-report: tablica wyniku, skład, zdarzenia, przycisk „Przelicz wyniki”).
 * Podgląd: season-list, zapis: season-edit.
 * Uwaga: nie nazywaj własności "slots" ani "rows" – Livewire rezerwuje część nazw.
 */
new class extends Component {
    #[Url(as: 'season', except: 0)]
    public int $seasonId = 0;

    #[Url(as: 'matchday', except: 0)]
    public int $number = 0;

    public function mount(): void
    {
        if (!Season::whereKey($this->seasonId)->exists()) {
            $this->seasonId = Season::current()?->id ?? (int) Season::orderByDesc('number')->value('id');
        }

        $this->pickDefaultMatchday();
    }

    public function render(): View
    {
        return $this->view()->title(__('Results'));
    }

    public function updatedSeasonId(): void
    {
        unset($this->matchdays, $this->matchday, $this->season);
        $this->number = 0;
        $this->pickDefaultMatchday();
    }

    public function updatedNumber(): void
    {
        unset($this->matchday);
    }

    /** Domyślnie pierwsza kolejka bez wyniku (a gdy wszystkie mają wynik, ostatnia). */
    private function pickDefaultMatchday(): void
    {
        if ($this->number > 0 && $this->matchdays->firstWhere('number', $this->number)) {
            return;
        }

        $pending = $this->matchdays->first(fn($m) => $m->status !== MatchdayStatus::Played);
        $this->number = $pending?->number ?? ($this->matchdays->last()?->number ?? 0);
    }

    /* ==================================================================
     | DANE
     * ================================================================*/

    #[Computed]
    public function seasons()
    {
        return Season::orderByDesc('number')->get();
    }

    #[Computed]
    public function season(): ?Season
    {
        return Season::find($this->seasonId);
    }

    #[Computed]
    public function matchdays()
    {
        return Matchday::where('season_id', $this->seasonId)->orderBy('number')->get();
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        return $this->matchdays->firstWhere('number', $this->number);
    }

    #[Computed]
    public function blocker(): ?string
    {
        if (!$this->matchday) {
            return null;
        }

        try {
            SaveMatchdayResult::ensureEditable($this->matchday);
        } catch (DomainException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** Po zapisie wyniku albo przeliczeniu w raporcie meczu (status kolejki w nagłówku). */
    #[On('match-report-saved')]
    public function refreshMatchday(): void
    {
        unset($this->matchdays, $this->matchday, $this->blocker);
    }

}; ?>

@php
    $played = $this->matchdays->where('status', \App\Enums\MatchdayStatus::Played)->count();
    $all = $this->matchdays->count();
@endphp

<div class="flex h-full w-full flex-1 flex-col gap-6">
    <x-admin-hero :title="__('Results')" icon="clipboard-document-check"
        :subtitle="__('Enter the Lech score, the line-up and the events. Every click is saved at once, then recalculate the matchday.')"
        :eyebrow="$this->matchday ? __('Matchday :number', ['number' => $this->matchday->number]).' · '.$this->matchday->fixture : null">
        @if ($all > 0)
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                <x-admin-hero-stat :value="$played.'/'.$all" :label="__('Played matchdays')" :percent="round($played / $all * 100)" />
                @if ($this->matchday)
                    <x-admin-hero-stat :value="$this->matchday->status->label()" :label="__('Status')"
                        :tone="$this->matchday->status === \App\Enums\MatchdayStatus::Played ? 'good' : ($this->blocker ? 'warn' : null)" />
                    <x-admin-hero-stat class="col-span-2 sm:col-span-1" :value="$this->matchday->kickoff_at ? $this->matchday->kickoff_at->translatedFormat('j M, H:i') : __('not set yet')" :label="__('Kickoff')" />
                @endif
            </div>
        @endif
    </x-admin-hero>

    @if ($this->seasons->isNotEmpty() || $this->matchdays->isNotEmpty())
        <div class="flex flex-col gap-3 rounded-2xl border border-ui-line bg-ui-surface p-3 sm:flex-row sm:items-end sm:p-4">
            @if ($this->seasons->isNotEmpty())
                <div class="w-full shrink-0 sm:w-56">
                    <x-ui.select wire:model.live="seasonId" :label="__('Season')">
                        @foreach ($this->seasons as $option)
                            <x-ui.select.option :value="$option->id">{{ $option->title }} ({{ $option->status->label() }})
                            </x-ui.select.option>
                        @endforeach
                    </x-ui.select>
                </div>
            @endif

            @if ($this->matchdays->isNotEmpty())
                <x-ui.filter-pills model="number" :value="$number" :label="__('Matchday')" scroll class="min-w-0 flex-1"
                    :options="$this->matchdays->mapWithKeys(fn ($o) => [$o->number => $o->number.'. '.(filled($o->opponent) ? $o->opponent : '–')])->all()" />
            @endif
        </div>
    @endif

    @if (!$this->season || !$this->matchday)
        <x-ui.card class="space-y-4">
            <x-ui.heading>{{ __('No matchdays yet.') }}</x-ui.heading>
            <div>
                <x-ui.btn :href="route('dashboard.matchdays')" wire:navigate>{{ __('Go to matchdays') }}</x-ui.btn>
            </div>
        </x-ui.card>
    @else
        @if ($this->blocker)
            <x-ui.callout variant="warning" icon="lock-closed" :heading="$this->blocker">
                @if (\App\Actions\Results\SaveMatchdayResult::canEdit($this->matchday, lineup: true))
                    <p class="text-ui-muted">{{ __('You can already enter the line-up: it is usually known about an hour before the match.') }}</p>
                @endif
            </x-ui.callout>
        @endif

        <livewire:pages::dashboard.match-report :lech-match-id="(int) $this->matchday->lech_match_id" :matchday-id="$this->matchday->id"
            :key="'report-' . $this->matchday->id" />
    @endif
</div>
