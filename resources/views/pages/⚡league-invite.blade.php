<?php

use App\Models\PrivateLeague;
use App\Support\PrivateLeagues;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Zaproszenie do prywatnej ligi (/ligi/zaproszenie/{kod}, 25.12.2026): nazwa ligi, założyciel, liczba graczy
 * i przycisk „Dołącz”. Gość zakłada konto albo się loguje i wraca tutaj (url.intended), członek ligi od razu trafia
 * do jej tabeli. Zły albo wymieniony kod = 404.
 */
new #[Layout('layouts::public')] class extends Component {
    #[Locked]
    public int $leagueId;

    public function mount(string $code): void
    {
        abort_unless(PrivateLeagues::on(), 404);
        $league = PrivateLeagues::findByCode($code);
        abort_unless($league !== null, 404);
        $this->leagueId = $league->id;

        if (! auth()->check()) {
            session()->put('url.intended', $league->inviteUrl());

            return;
        }
        if ($league->hasMember(auth()->id())) {
            $this->redirectRoute('leagues.show', ['league' => $league->id], navigate: true);
        }
    }

    public function render(): View
    {
        return $this->view()->title(__('Invite to a private league'));
    }

    public function league(): PrivateLeague
    {
        return PrivateLeague::with('owner')->withCount('members')->findOrFail($this->leagueId);
    }

    public function join(): void
    {
        $user = auth()->user();
        if (! $user) {
            return;
        }
        try {
            PrivateLeagues::join($user, $this->league());
            $this->dispatch('ui-toast', variant: 'success', text: __('Welcome to the league!'));
            $this->redirectRoute('leagues.show', ['league' => $this->leagueId], navigate: true);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());
        }
    }
}; ?>

@php
    $league = $this->league();
    $members = (int) $league->getAttribute('members_count');
    $full = $members >= PrivateLeagues::MAX_MEMBERS;
@endphp

<div class="mx-auto flex w-full max-w-md flex-col gap-3.5 py-6">
    <x-ui.card hero class="space-y-3 text-center">
        <p class="text-xs font-bold uppercase tracking-[.3em] opacity-80">{{ __('Private league') }}</p>
        <p class="font-display text-2xl font-semibold uppercase">{{ $league->name }}</p>
        <p class="text-sm opacity-90">{{ __(':team invites you to the league', ['team' => PrivateLeagues::teamName($league->owner)]) }} · {{ trans_choice(':count player|:count players', $members, ['count' => $members]) }}</p>
        <p class="text-sm opacity-90">{{ __('Tip :club matches in :game_name and compete in your own table with friends. The same points as in the game, free of charge.') }}</p>
    </x-ui.card>

    @if ($full)
        <x-ui.card class="text-center text-sm text-ui-muted">{{ __('This league is full (:count players).', ['count' => PrivateLeagues::MAX_MEMBERS]) }}</x-ui.card>
    @elseif (auth()->check())
        @if (PrivateLeagues::canPlay(auth()->user()))
            <x-ui.button wire:click="join">{{ __('Join the league') }}</x-ui.button>
        @else
            <x-ui.card class="text-center text-sm text-ui-muted">{{ __('Confirm your email to play in private leagues.') }}</x-ui.card>
        @endif
    @else
        <x-ui.button :href="route('register')">{{ __('Create a free account') }}</x-ui.button>
        <x-ui.button variant="ghost" :href="route('login')">{{ __('Log in') }}</x-ui.button>
        <p class="text-center text-xs text-ui-muted">{{ __('After signing up you come back here and join with one tap.') }}</p>
    @endif
</div>
