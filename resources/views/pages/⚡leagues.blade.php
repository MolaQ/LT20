<?php

use App\Models\PrivateLeague;
use App\Support\PrivateLeagues;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Moje prywatne ligi (/ligi, 25.12.2026, App\Support\PrivateLeagues): ligi gracza z miejscem i punktami w bieżącym
 * sezonie, założenie nowej ligi i dołączenie kodem od znajomego. Tylko przy włączonym module Modules::PRIVATE_LEAGUES.
 */
new #[Layout('layouts::public')] class extends Component {
    public string $name = '';

    public string $code = '';

    public function mount(): void
    {
        abort_unless(PrivateLeagues::on(), 404);
    }

    public function render(): View
    {
        return $this->view()->title(__('Private leagues'));
    }

    /** @return list<array{league: PrivateLeague, members: int, place: array{place: int, of: int, points: int}|null}> */
    #[Computed]
    public function mine(): array
    {
        $user = auth()->user();
        if (! $user) {
            return [];
        }
        $season = PrivateLeagues::defaultSeason();

        return $user->privateLeagues()->with('owner')->withCount('members')->orderBy('private_leagues.name')->get()
            ->map(fn (PrivateLeague $league) => [
                'league' => $league,
                'members' => (int) $league->getAttribute('members_count'),
                'place' => PrivateLeagues::placeOf($league, $season, (int) $user->id),
            ])->all();
    }

    public function create(): void
    {
        $user = auth()->user();
        if (! $user) {
            return;
        }
        try {
            $league = PrivateLeagues::create($user, $this->name);
            $this->redirectRoute('leagues.show', ['league' => $league->id], navigate: true);
        } catch (DomainException $e) {
            $this->addError('name', $e->getMessage());
        }
    }

    public function join(): void
    {
        $user = auth()->user();
        if (! $user) {
            return;
        }
        $league = PrivateLeagues::findByCode($this->code);
        if (! $league) {
            $this->addError('code', __('No league with this code. Check it with the founder.'));

            return;
        }
        try {
            if (! $league->hasMember((int) $user->id)) {
                PrivateLeagues::join($user, $league);
            }
            $this->redirectRoute('leagues.show', ['league' => $league->id], navigate: true);
        } catch (DomainException $e) {
            $this->addError('code', $e->getMessage());
        }
    }
}; ?>

@php
    $season = PrivateLeagues::defaultSeason();
@endphp

<div class="flex flex-col gap-3.5">
    <x-page-banner :title="__('Private leagues')"
        :subtitle="__('Your own table with friends, colleagues or your fan club, from the same points as the game. Premium players found leagues, anyone can join.')" />

    <x-ui.section-title>{{ __('Your leagues') }}</x-ui.section-title>
    @if ($this->mine === [])
        <x-ui.card class="text-sm text-ui-muted">{{ __('You are not in any private league yet. Found one below or join with a code from a friend.') }}</x-ui.card>
    @else
        <x-ui.card class="divide-y divide-ui-line !py-1">
            @foreach ($this->mine as $item)
                @php $league = $item['league']; @endphp
                <a href="{{ route('leagues.show', $league) }}" wire:navigate wire:key="pl-{{ $league->id }}" class="group flex items-center gap-3 py-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-club/10 text-club"><x-ui.icon name="user-group" variant="mini" class="size-5" /></span>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate font-semibold group-hover:text-club group-hover:underline">{{ $league->name }}</span>
                        <span class="block text-xs text-ui-muted">
                            {{ trans_choice(':count player|:count players', $item['members'], ['count' => $item['members']]) }}
                            @if ($league->owner_id === auth()->id()) · {{ __('You founded it') }} @endif
                        </span>
                    </span>
                    @if ($item['place'] && $season)
                        <span class="shrink-0 text-end">
                            <span class="block font-display text-lg font-black tabular-nums text-club">{{ $item['place']['place'] }}.</span>
                            <span class="block text-xs tabular-nums text-ui-muted">{{ trans_choice(':count pt|:count pts', $item['place']['points'], ['count' => $item['place']['points']]) }}</span>
                        </span>
                    @endif
                    <x-ui.icon name="chevron-right" variant="micro" class="shrink-0 text-ui-muted" />
                </a>
            @endforeach
        </x-ui.card>
    @endif

    <div class="grid gap-3.5 md:grid-cols-2">
        <x-ui.card class="space-y-3">
            <p class="font-display text-lg font-semibold uppercase">{{ __('Found a league') }}</p>
            <p class="text-sm text-ui-muted">{{ __('Give it a name, then send the invite link to your friends. Up to :count players.', ['count' => PrivateLeagues::MAX_MEMBERS]) }}</p>
            @if (PrivateLeagues::canFound(auth()->user()))
                <form wire:submit="create" class="space-y-3">
                    <x-ui.input wire:model="name" maxlength="{{ PrivateLeagues::NAME_MAX }}" :placeholder="__('e.g. Office league, Fan club Kórnik')" />
                    <x-ui.btn type="submit" variant="primary" icon="plus">{{ __('Found the league') }}</x-ui.btn>
                </form>
            @else
                <p class="text-sm">{{ __('Founding a league is a premium feature. Joining one with a link or a code is free for everyone.') }}</p>
                <x-ui.btn size="sm" variant="primary" icon="star" :href="route('support')" wire:navigate>{{ __('Get premium') }}</x-ui.btn>
            @endif
        </x-ui.card>

        <x-ui.card class="space-y-3">
            <p class="font-display text-lg font-semibold uppercase">{{ __('Join with a code') }}</p>
            <p class="text-sm text-ui-muted">{{ __('Got a code instead of a link? Type it here.') }}</p>
            <form wire:submit="join" class="space-y-3">
                <x-ui.input wire:model="code" maxlength="12" autocapitalize="characters" autocomplete="off" placeholder="ABCD2345" class="font-mono" />
                <x-ui.btn type="submit" icon="arrow-right-end-on-rectangle">{{ __('Join') }}</x-ui.btn>
            </form>
        </x-ui.card>
    </div>
</div>
