<?php

use App\Models\PrivateLeague;
use App\Models\Season;
use App\Models\User;
use App\Support\PrivateLeagues;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts::shell')] class extends Component {
    public string $name = '';

    public string $joinCode = '';

    public int $leagueId = 0;

    public function mount(): void
    {
        $this->leagueId = (int) ($this->leagues->first()?->id ?? 0);
    }

    public function render(): View
    {
        return $this->view()->title(__('Private leagues'));
    }

    private function me(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    /** @return Collection<int, PrivateLeague> */
    #[Computed]
    public function leagues(): Collection
    {
        $season = Season::current();
        if (! $season) {
            return collect();
        }

        return PrivateLeague::with(['owner', 'members'])
            ->where('season_id', $season->id)
            ->whereHas('members', fn ($query) => $query->whereKey($this->me()->id))
            ->orderByRaw('owner_id = ? desc', [$this->me()->id])
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function selected(): ?PrivateLeague
    {
        return $this->leagues->firstWhere('id', $this->leagueId) ?? $this->leagues->first();
    }

    /** @return list<array{place: int, user: User, points: int, tips: int, exact: int, diff: int, outcome: int}> */
    #[Computed]
    public function ranking(): array
    {
        return $this->selected ? PrivateLeagues::ranking($this->selected) : [];
    }

    #[Computed]
    public function canCreate(): bool
    {
        return $this->selectedSeasonId() !== null
            && ! PrivateLeague::where('season_id', $this->selectedSeasonId())
                ->where('owner_id', $this->me()->id)
                ->exists();
    }

    public function select(int $leagueId): void
    {
        abort_unless($this->leagues->contains('id', $leagueId), 404);
        $this->leagueId = $leagueId;
        unset($this->selected, $this->ranking);
    }

    public function create(): void
    {
        $this->validate(['name' => ['required', 'string', 'min:3', 'max:60']]);

        try {
            $league = PrivateLeagues::create($this->me(), $this->name);
            $this->leagueId = $league->id;
            $this->name = '';
            $this->refresh();
            $this->dispatch('ui-toast', variant: 'success', text: __('Private league created. Invite your friends!'));
        } catch (DomainException $exception) {
            $this->addError('name', $exception->getMessage());
        }
    }

    public function join(): void
    {
        $this->validate(['joinCode' => ['required', 'alpha_num', 'size:8']]);
        $seasonId = $this->selectedSeasonId();
        $league = $seasonId
            ? PrivateLeague::where('season_id', $seasonId)->where('invite_code', Str::upper($this->joinCode))->first()
            : null;

        if (! $league) {
            $this->addError('joinCode', __('No private league was found with this code.'));

            return;
        }

        try {
            PrivateLeagues::join($league, $this->me());
            $this->leagueId = $league->id;
            $this->joinCode = '';
            $this->refresh();
            $this->dispatch('ui-toast', variant: 'success', text: __('You joined the private league :name.', ['name' => $league->name]));
        } catch (DomainException $exception) {
            $this->addError('joinCode', $exception->getMessage());
        }
    }

    public function remove(int $userId): void
    {
        $league = $this->selected;
        $member = $league?->members()->whereKey($userId)->first();
        abort_unless($league && $member, 404);

        try {
            PrivateLeagues::remove($league, $this->me(), $member);
            $this->refresh();
            $this->dispatch('ui-toast', variant: 'success', text: __('Member removed.'));
        } catch (DomainException $exception) {
            $this->dispatch('ui-toast', variant: 'danger', text: $exception->getMessage());
        }
    }

    public function leave(): void
    {
        $league = $this->selected;
        abort_unless($league, 404);
        if ($league->owner_id === $this->me()->id) {
            return;
        }

        $league->members()->detach($this->me()->id);
        $this->leagueId = 0;
        $this->refresh();
        $this->dispatch('ui-toast', variant: 'success', text: __('You left the private league.'));
    }

    private function selectedSeasonId(): ?int
    {
        return Season::current()?->id;
    }

    private function refresh(): void
    {
        unset($this->leagues, $this->selected, $this->ranking, $this->canCreate);
    }
}; ?>

@php
    $league = $this->selected;
    $me = auth()->id();
@endphp

<div class="flex flex-col gap-3.5">
    <x-page-banner :eyebrow="Season::current()?->title" :title="__('Private leagues')"
        :subtitle="__('Create a table for friends and compare the points from your tips in the current season.')" />

    @if ($this->leagues->isEmpty())
        <x-ui.card class="space-y-2 text-center">
            <div class="mx-auto grid size-12 place-items-center rounded-2xl bg-club/10 text-club">
                <x-ui.icon name="users" class="size-7" />
            </div>
            <p class="font-display text-xl font-semibold uppercase">{{ __('Play with your own group') }}</p>
            <p class="text-sm text-ui-muted">{{ __('Create a league or join with an eight-character code. Everyone starts with the same tip-point rules.') }}</p>
        </x-ui.card>
    @else
        <div class="flex gap-2 overflow-x-auto pb-1 [scrollbar-width:none]">
            @foreach ($this->leagues as $item)
                <button type="button" wire:click="select({{ $item->id }})" wire:key="league-{{ $item->id }}"
                    @class(['flex min-h-11 shrink-0 items-center gap-2 rounded-xl border px-3 text-sm font-semibold transition', 'border-club bg-club/10 text-club' => $item->id === $league?->id, 'border-ui-line bg-ui-card hover:border-club/40' => $item->id !== $league?->id])>
                    <x-ui.icon name="users" variant="micro" />{{ $item->name }}
                </button>
            @endforeach
        </div>
    @endif

    @if ($league)
        <x-ui.card class="space-y-3">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="font-display text-2xl font-semibold uppercase">{{ $league->name }}</p>
                    <p class="text-sm text-ui-muted">{{ trans_choice(':count player|:count players', $league->members->count(), ['count' => $league->members->count()]) }} · {{ __('Owner: :name', ['name' => $league->owner->team_name ?: $league->owner->name]) }}</p>
                </div>
                @if ($league->owner_id !== $me)
                    <x-ui.button size="sm" variant="ghost" wire:click="leave" wire:confirm="{{ __('Leave this private league?') }}">{{ __('Leave league') }}</x-ui.button>
                @endif
            </div>
            <x-ui.separator />
            <p class="text-xs font-semibold uppercase tracking-wider text-ui-muted">{{ __('Invite code') }}</p>
            <div x-data="{ copied: false }" class="flex flex-wrap items-center gap-2">
                <span class="rounded-xl bg-ui-raised px-3 py-2 font-display text-xl font-bold tracking-[.18em]">{{ $league->invite_code }}</span>
                <x-ui.button size="sm" variant="ghost" x-on:click="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from($league->inviteUrl()) }}); copied = true">
                    <span x-text="copied ? @js(__('Copied')) : @js(__('Copy invite link'))">{{ __('Copy invite link') }}</span>
                </x-ui.button>
            </div>
        </x-ui.card>

        <x-ui.section-title>{{ __('League table') }}</x-ui.section-title>
        <x-ui.card class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-xs uppercase tracking-wider text-ui-muted">
                    <tr>
                        <th class="py-2 pe-2 text-start">#</th>
                        <th class="py-2 pe-2 text-start">{{ __('Team') }}</th>
                        <th class="px-2 py-2 text-end">{{ __('Tips') }}</th>
                        <th class="px-2 py-2 text-end">{{ __('Exact') }}</th>
                        <th class="ps-2 py-2 text-end">{{ __('Pts') }}</th>
                        @if ($league->owner_id === $me)
                            <th class="w-10 py-2 ps-2"></th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-ui-line">
                    @foreach ($this->ranking as $row)
                        <tr wire:key="member-{{ $row['user']->id }}" @class(['font-bold text-club' => $row['user']->id === $me])>
                            <td class="py-2.5 pe-2 tabular-nums">{{ $row['place'] }}.</td>
                            <td class="max-w-[14rem] py-2.5 pe-2">
                                <a href="{{ route('team.show', $row['user']) }}" wire:navigate class="flex min-w-0 items-center gap-2 hover:underline">
                                    <x-crest :team="$row['user']" :size="18" />
                                    <span class="truncate">{{ $row['user']->team_name ?: $row['user']->name }}</span>
                                    @if ($row['user']->id === $league->owner_id)
                                        <x-ui.chip>{{ __('Owner') }}</x-ui.chip>
                                    @endif
                                </a>
                            </td>
                            <td class="px-2 py-2.5 text-end tabular-nums">{{ $row['tips'] }}</td>
                            <td class="px-2 py-2.5 text-end tabular-nums">{{ $row['exact'] }}</td>
                            <td class="ps-2 py-2.5 text-end font-bold tabular-nums">{{ $row['points'] }}</td>
                            @if ($league->owner_id === $me)
                                <td class="py-2.5 ps-2 text-end">
                                    @if ($row['user']->id !== $me)
                                        <button type="button" wire:click="remove({{ $row['user']->id }})" wire:confirm="{{ __('Remove this player from the private league?') }}"
                                            class="grid size-8 place-items-center rounded-lg text-ui-muted hover:bg-bad/10 hover:text-bad" aria-label="{{ __('Remove player') }}">
                                            <x-ui.icon name="trash" variant="micro" />
                                        </button>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-ui.card>
        <p class="text-xs text-ui-muted">{{ __('Points for the same tip are counted once, even when the player participates in several competitions. Ties are decided by exact scores, goal differences, outcomes and tip count.') }}</p>
    @endif

    <div class="grid gap-3.5 md:grid-cols-2">
        @if ($this->canCreate)
            <x-ui.card class="space-y-3">
                <x-ui.heading size="lg">{{ __('Create a private league') }}</x-ui.heading>
                <x-ui.text>{{ __('You can own one league per season and invite up to 50 players.') }}</x-ui.text>
                <form wire:submit="create" class="space-y-3">
                    <x-ui.input wire:model="name" :placeholder="__('League name')" />
                    @error('name') <p class="text-xs text-bad">{{ $message }}</p> @enderror
                    <x-ui.button type="submit" icon="plus">{{ __('Create league') }}</x-ui.button>
                </form>
            </x-ui.card>
        @endif

        <x-ui.card class="space-y-3">
            <x-ui.heading size="lg">{{ __('Join with a code') }}</x-ui.heading>
            <x-ui.text>{{ __('Enter the code received from a friend. You can belong to up to five private leagues in one season.') }}</x-ui.text>
            <form wire:submit="join" class="space-y-3">
                <x-ui.input wire:model="joinCode" :placeholder="__('Eight-character code')" maxlength="8" class="uppercase" />
                @error('joinCode') <p class="text-xs text-bad">{{ $message }}</p> @enderror
                <x-ui.button type="submit" variant="ghost" icon="arrow-right-end-on-rectangle">{{ __('Join league') }}</x-ui.button>
            </form>
        </x-ui.card>
    </div>
</div>
