<?php

use App\Models\PrivateLeague;
use App\Models\Season;
use App\Support\PrivateLeagues;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

new #[Layout('layouts::public')] class extends Component {
    #[Locked]
    public int $leagueId;

    public function mount(string $code): void
    {
        $league = PrivateLeague::with('owner')
            ->where('invite_code', Str::upper($code))
            ->firstOrFail();
        abort_unless($league->season_id === Season::current()?->id, 404);
        $this->leagueId = $league->id;

        if (! auth()->check()) {
            session()->put('private_league_code', $league->invite_code);
            session()->put('url.intended', route('private-leagues.invite', $league->invite_code));
        } else {
            session()->forget('private_league_code');
        }
    }

    public function render(): View
    {
        return $this->view()->title(__('Private league invitation'));
    }

    public function league(): PrivateLeague
    {
        return PrivateLeague::with(['owner', 'members'])->findOrFail($this->leagueId);
    }

    public function join(): void
    {
        $user = auth()->user();
        if (! $user) {
            return;
        }
        if (! $user->hasVerifiedEmail()) {
            $this->redirect(route('verification.notice'), navigate: false);

            return;
        }

        try {
            PrivateLeagues::join($this->league(), $user);
            session()->forget('private_league_code');
            $this->redirectRoute('private-leagues', navigate: true);
        } catch (DomainException $exception) {
            $this->dispatch('ui-toast', variant: 'danger', text: $exception->getMessage());
        }
    }
}; ?>

@php
    $league = $this->league();
    $ownerName = $league->owner->team_name ?: $league->owner->name;
@endphp

<div class="mx-auto flex w-full max-w-md flex-col gap-3.5 py-6">
    <x-ui.card hero class="space-y-4 text-center">
        <div class="mx-auto grid size-14 place-items-center rounded-2xl bg-white/10 ring-1 ring-white/10">
            <x-ui.icon name="users" class="size-8" />
        </div>
        <p class="text-xs font-bold uppercase tracking-[.3em] opacity-80">{{ __('Private league') }}</p>
        <p class="font-display text-2xl font-semibold uppercase">{{ __('Join :name', ['name' => $league->name]) }}</p>
        <p class="text-sm opacity-90">{{ __(':owner invites you to compare tip points with the whole group throughout the season.', ['owner' => $ownerName]) }}</p>
        <p class="text-xs opacity-75">{{ trans_choice(':n player in the league|:n players in the league', $league->members->count(), ['n' => $league->members->count()]) }}</p>
    </x-ui.card>

    @auth
        @if ($league->members->contains('id', auth()->id()))
            <x-ui.button :href="route('private-leagues')">{{ __('Open your private leagues') }}</x-ui.button>
        @else
            <x-ui.button wire:click="join">{{ __('Join private league') }}</x-ui.button>
        @endif
    @else
        <x-ui.button :href="route('register')">{{ __('Create a free account') }}</x-ui.button>
        <x-ui.button variant="ghost" :href="route('login')">{{ __('Log in') }}</x-ui.button>
    @endauth
</div>
