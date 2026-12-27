<?php

use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\SeasonTeam;
use App\Support\PreMatch;
use App\Support\Rivals;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Uniwersalne okno pojedynku dwóch zespołów #LechTYPER, osadzone raz w layoucie publicznym.
 * Otwiera je zdarzenie „show-duel” z id meczu, np. wire:click="$dispatch('show-duel', { id: 12 })"
 * (strona wyników, zakładka Rozgrywki na /tips). Treść: partials/duel-card.
 */
new class extends Component {
    public ?int $fixtureId = null;

    #[On('show-duel')]
    public function open(int $id): void
    {
        $this->fixtureId = $id;
        unset($this->card);
        $this->dispatch('ui-sheet', name: 'duel-details');
    }

    /** Dane pojedynku (App\Support\Rivals::fixture) z rozgrywkami, rundą i meczem Lecha tej kolejki. */
    #[Computed]
    public function card(): ?array
    {
        $fixture = $this->fixtureId ? Fixture::with('competition')->find($this->fixtureId) : null;

        if (!$fixture) {
            return null;
        }

        $competition = $fixture->competition;
        // Mecz pucharowy (Puchar Polski, faza pucharowa pucharów europejskich): zwycięzca i kolejność zapisu typu.
        $isCup = $competition->type->decidedByTime($fixture->round);
        $matchday = Matchday::where('season_id', $competition->season_id)->where('number', $fixture->round)->first();

        return Rivals::fixture($fixture, $matchday, auth()->user()) + [
            'round' => $fixture->round,
            'stake_fixture_id' => $fixture->id,
            'matchday' => $matchday,
            'competition_name' => $competition->name ?: $competition->type->label(),
            'round_label' => $competition->type->stageLabel($fixture->round),
            'is_cup' => $isCup,
            // Przed gwizdkiem szanse na zwycięstwo: zespół oglądającego z jego ustawień, reszta ze średnich.
            'pre_match' => $matchday && $matchday->isOpenForTips() ? PreMatch::fixture($matchday, $fixture, $this->viewerTeam($competition->season_id)) : null,
        ];
    }

    private function viewerTeam(int $seasonId): ?SeasonTeam
    {
        $user = auth()->user();

        return $user ? SeasonTeam::where('season_id', $seasonId)->where('user_id', $user->id)->first() : null;
    }
}; ?>

<div>
    <x-ui.sheet name="duel-details" wide>
        @if ($card = $this->card)
            @include('partials.duel-card', [
                'card' => $card,
                'competitionName' => $card['competition_name'],
                'roundLabel' => $card['round_label'],
                'isCup' => $card['is_cup'],
            ])
        @endif
    </x-ui.sheet>
</div>
