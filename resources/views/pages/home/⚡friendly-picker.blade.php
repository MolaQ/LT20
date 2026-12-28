<?php

use App\Models\Matchday;
use App\Models\User;
use App\Support\Friendlies;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Sparing bez przechodzenia na stronę sparingów (MolaQ, 28.12.2026): okno z listą drużyn z wolnym miejscem i losowaniem,
 * osadzone raz w layoucie (zalogowani). Otwiera je $dispatch('friendly-pick', { matchday: id }) z planszy składów
 * i z „Twoich rozgrywek”, a $dispatch('friendly-draw', { matchday: id }) od razu losuje rywala (Friendlies::draw).
 * Wybrany albo wylosowany rywal niczego nie przyjmuje: sparing jest umówiony od razu i bez cofania, a skład ustawiony
 * na miejscu z puli zostaje. Po umówieniu zdarzenie „friendly-arranged” odświeża planszę i kafelki.
 */
new class extends Component {
    public ?int $matchdayId = null;

    public string $search = '';

    #[On('friendly-pick')]
    public function open(int $matchday): void
    {
        $this->matchdayId = $matchday;
        $this->search = '';
        unset($this->matchday, $this->teams);
        $this->dispatch('ui-sheet', name: 'friendly-picker');
    }

    #[On('friendly-draw')]
    public function draw(int $matchday): void
    {
        $this->matchdayId = $matchday;
        unset($this->matchday);
        $md = $this->matchday;
        if (! $md || ! auth()->check()) {
            return;
        }

        try {
            $friendly = Friendlies::draw($this->me(), $md);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());

            return;
        }

        $this->arranged($friendly->rivalName($this->me()->id));
    }

    public function pick(int $userId): void
    {
        $md = $this->matchday;
        $rival = User::find($userId);
        if (! $md || ! $rival || ! auth()->check()) {
            return;
        }

        try {
            Friendlies::challenge($this->me(), $md, $rival);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());

            return;
        }

        $this->arranged(Friendlies::teamName($rival));
    }

    private function arranged(string $team): void
    {
        unset($this->teams);
        $this->dispatch('ui-sheet', name: 'friendly-picker', open: false);
        $this->dispatch('friendly-arranged');
        $this->dispatch('ui-toast', variant: 'success', text: __('Friendly arranged: :team. Set your squad!', ['team' => $team]));
    }

    private function me(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    /** Kolejka z okna, tylko gdy można na nią umawiać sparingi. */
    #[Computed]
    public function matchday(): ?Matchday
    {
        $md = $this->matchdayId ? Matchday::find($this->matchdayId) : null;

        return Friendlies::arrangeable($md) ? $md : null;
    }

    /**
     * Drużyny z wolnym miejscem: najpierw te, z którymi gracz jeszcze nie grał w sezonie, potem według listy sezonu.
     *
     * @return list<array{user: User, played: int, auto: bool}>
     */
    #[Computed]
    public function teams(): array
    {
        $md = $this->matchday;
        if (! $md || ! auth()->check()) {
            return [];
        }

        $me = $this->me();
        $rivals = Friendlies::activeFor($me->id, $md)->map(fn ($friendly) => $friendly->rivalOf($me->id)?->id)->filter()->all();
        $met = Friendlies::meetings($me->id, $md->season_id);
        $rank = \App\Support\FriendlyPairing::rank($md->season_id);
        $needle = mb_strtolower(trim($this->search));

        $rows = [];
        foreach (Friendlies::available($md, $me->id) as $row) {
            $user = $row['user'];
            $name = Friendlies::teamName($user);
            if (in_array($user->id, $rivals, true) || ($needle !== '' && ! str_contains(mb_strtolower($name), $needle))) {
                continue;
            }
            $rows[] = ['user' => $user, 'played' => $met[$user->id] ?? 0, 'auto' => $row['auto'], 'rank' => $rank[$user->id] ?? PHP_INT_MAX];
        }
        usort($rows, fn ($a, $b) => [$a['played'], $a['rank'], Friendlies::teamName($a['user'])] <=> [$b['played'], $b['rank'], Friendlies::teamName($b['user'])]);

        return array_map(fn ($row) => ['user' => $row['user'], 'played' => $row['played'], 'auto' => $row['auto']], array_slice($rows, 0, 60));
    }

    public function updatedSearch(): void
    {
        unset($this->teams);
    }
}; ?>

<div>
    <x-ui.sheet name="friendly-picker" :title="__('Pick a friendly rival')">
        @php $md = $this->matchday; @endphp
        @if (! $md)
            <p class="text-sm text-ui-muted">{{ __('Friendlies can be arranged only until the kick-off of an open matchday.') }}</p>
        @else
            <p class="-mt-2 text-sm text-ui-muted">
                {{ __('Matchday :number', ['number' => $md->number]) }} · {{ __('teams with a free slot. The friendly is arranged at once and cannot be undone.') }}
            </p>
            <div class="flex flex-wrap items-center gap-2">
                <div class="min-w-0 flex-1">
                    <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search for a team')" />
                </div>
                <button type="button" wire:click="draw({{ $md->id }})" wire:loading.attr="disabled"
                    class="comp-chip inline-flex items-center gap-1.5 rounded-full px-3 py-2 text-sm font-bold shadow-sm"
                    style="{{ \App\Support\CompetitionColors::style(Friendlies::COLORS) }}">
                    <x-ui.icon name="sparkles" variant="micro" class="size-4" />{{ __('Draw a rival now') }}
                </button>
            </div>
            <ul class="divide-y divide-ui-line">
                @forelse ($this->teams as $row)
                    <li wire:key="pick-{{ $row['user']->id }}" class="flex items-center gap-3 py-2.5">
                        <x-crest :user-id="$row['user']->id" :size="28" class="shrink-0" />
                        <span class="min-w-0 flex-1">
                            <span class="block truncate font-semibold">{{ Friendlies::teamName($row['user']) }}</span>
                            <span class="block text-xs text-ui-muted">{{ $row['played'] === 0 ? __('not played yet') : __('played you :n×', ['n' => $row['played']]) }}</span>
                        </span>
                        <button type="button" wire:click="pick({{ $row['user']->id }})" wire:loading.attr="disabled"
                            class="comp-chip shrink-0 rounded-full px-3 py-1.5 text-xs font-bold shadow-sm"
                            style="{{ \App\Support\CompetitionColors::style(Friendlies::COLORS) }}">{{ __('Play') }}</button>
                    </li>
                @empty
                    <li class="py-4 text-center text-sm text-ui-muted">{{ __('No team with a free slot.') }}</li>
                @endforelse
            </ul>
        @endif
    </x-ui.sheet>
</div>
