<?php

use App\Models\LechMatch;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Raport meczu Lecha z kalendarza, który nie jest kolejką gry (mecz archiwalny): wynik, skład i zdarzenia
 * (pages::dashboard.match-report). Doświadczenie z tych meczów ustawia kolejność zawodników w panelu wyniku,
 * do klubów graczy się nie liczy. Mecz przypisany do kolejki ma raport w panelu wyników.
 */
new class extends Component {
    public LechMatch $lechMatch;

    public function render(): View
    {
        return $this->view()->title(__('Match report'));
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    <x-admin-hero :title="$lechMatch->fixture()" icon="document-text" :eyebrow="__('Match report')"
        :subtitle="($lechMatch->kickoff_at ? $lechMatch->kickoff_at->translatedFormat('j F Y, H:i') : __('not set yet')).($lechMatch->competitionLabel() ? ' · '.$lechMatch->competitionLabel() : '')">
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('dashboard.lech-calendar') }}" wire:navigate
                class="inline-flex items-center gap-1.5 rounded-xl bg-white/10 px-3 py-2 text-sm font-semibold ring-1 ring-white/15 transition hover:bg-white/20">
                <x-ui.icon name="arrow-left" variant="mini" class="size-4" />{{ __('Lech calendar') }}
            </a>
            @if ($lechMatch->matchday)
                <a href="{{ route('dashboard.results', ['season' => $lechMatch->matchday->season_id, 'matchday' => $lechMatch->matchday->number]) }}" wire:navigate
                    class="inline-flex items-center gap-1.5 rounded-xl bg-(--club-accent) px-3 py-2 text-sm font-bold text-(--club-deep) transition hover:brightness-105">
                    <x-ui.icon name="clipboard-document-check" variant="mini" class="size-4" />{{ __('Results') }}
                </a>
            @endif
        </div>
    </x-admin-hero>

    @if ($lechMatch->matchday)
        <x-ui.callout icon="information-circle" :heading="__('This match is a matchday of the game. Enter its result in the results panel.')">
            <x-slot name="actions">
                <x-ui.btn size="sm" :href="route('dashboard.results', ['season' => $lechMatch->matchday->season_id, 'matchday' => $lechMatch->matchday->number])" wire:navigate>{{ __('Results') }}</x-ui.btn>
            </x-slot>
        </x-ui.callout>
    @else
        <x-ui.text class="text-sm">{{ __('A match outside the game: its report counts only to the order of players in the result panel.') }}</x-ui.text>
        <livewire:pages::dashboard.match-report :lech-match-id="$lechMatch->id" :key="'archive-report-' . $lechMatch->id" />
    @endif
</div>
