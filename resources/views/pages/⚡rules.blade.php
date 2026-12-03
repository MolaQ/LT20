<?php

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** Zasady gry (skrót regulaminu 1.0) w akordeonie. */
new #[Layout('layouts::public')] class extends Component {
    public function render(): View
    {
        // Opis dla wyszukiwarek i podglądu linku (App\Support\Seo).
        \App\Support\Seo::description(__('Rules of #LechTYPER: how the tip is scored, how your squad plays, leagues, cups, promotions and trophies.'));

        return $this->view()->title(__('Rules of the game'));
    }
}; ?>

<div class="flex w-full flex-col gap-6">
    <x-page-banner :title="__('Rules of the game')" :subtitle="__('LechTYPER in a nutshell.')" />

    <x-accordion anchor="rule" :items="\App\Support\Guide::rules()" />
</div>
