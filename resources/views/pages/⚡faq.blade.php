<?php

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** Najczęstsze pytania (FAQ) w akordeonie. */
new #[Layout('layouts::public')] class extends Component {
    public function render(): View
    {
        // Opis dla wyszukiwarek i podglądu linku (App\Support\Seo).
        \App\Support\Seo::description(__('Frequently asked questions about #LechTYPER: tipping, squads, competitions, premium and your account.'));

        return $this->view()->title(__('FAQ'));
    }
}; ?>

<div class="flex w-full flex-col gap-6">
    <x-page-banner :title="__('FAQ')" :subtitle="__('LechTYPER in a nutshell.')" />

    <x-accordion anchor="faq" :items="\App\Support\Guide::faq()" />
</div>
