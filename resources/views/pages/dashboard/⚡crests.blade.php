<?php

use App\Models\SeasonTeam;
use App\Models\User;
use App\Support\Crests;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Herby drużyn w panelu (09.12.2026): herby graczy z listy sezonu, wyszukiwarka, filtr „zmienione przez gracza”
 * i edycja w oknie (ten sam edytor co w ustawieniach, App\Support\Crests). Herb zmieniony przez gracza ma oznaczenie
 * z datą; zmiana przez administratora je czyści. Podgląd: season-list, zapis: season-edit (sprawdza edytor).
 */
new class extends Component {
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    // Filtr: '' wszystkie, 'user' zmienione przez gracza.
    #[Url(as: 'filter', except: '')]
    public string $filter = '';

    public ?int $editId = null;

    public function render(): View
    {
        return $this->view()->title(__('Team crests'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    public function edit(int $userId): void
    {
        $this->editId = $userId;
        $this->dispatch('ui-sheet', name: 'crest-form');
    }

    #[On('crest-saved')]
    public function saved(): void
    {
        unset($this->stats);
        $this->dispatch('ui-sheet', name: 'crest-form', open: false);
    }

    /** Gracze z listy bieżącego sezonu (wszystkich, gdy listy jeszcze nie ma). */
    private function players()
    {
        $season = \App\Models\Season::current();
        $ids = $season ? SeasonTeam::where('season_id', $season->id)->whereNotNull('user_id')->pluck('user_id') : collect();

        return User::query()->when($ids->isNotEmpty(), fn ($q) => $q->whereIn('id', $ids), fn ($q) => $q->whereNotNull('team_name'));
    }

    #[Computed]
    public function stats(): array
    {
        return [
            'total' => $this->players()->count(),
            'user' => $this->players()->whereNotNull('crest_by_user_at')->count(),
        ];
    }

    #[Computed]
    public function teams()
    {
        $needle = trim($this->search);

        return $this->players()
            ->when($needle !== '', fn ($q) => $q->where(fn ($w) => $w->where('team_name', 'like', '%' . $needle . '%')->orWhere('name', 'like', '%' . $needle . '%')))
            ->when($this->filter === 'user', fn ($q) => $q->whereNotNull('crest_by_user_at')->orderByDesc('crest_by_user_at'))
            ->orderBy('team_name')
            ->paginate(48, ['id', 'name', 'team_name', 'crest', 'crest_by_user_at']);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    <x-admin-hero :title="__('Team crests')" icon="shield-check" :subtitle="__('Every team has its own crest. Here you can change any of them and see which ones the players changed themselves.')">
        <div class="grid grid-cols-2 gap-3 sm:max-w-md">
            <x-admin-hero-stat :label="__('Teams')" :value="$this->stats['total']" />
            <x-admin-hero-stat :label="__('Changed by the player')" :value="$this->stats['user']" />
        </div>
    </x-admin-hero>

    @unless (Crests::enabled())
        <x-ui.callout variant="warning" icon="exclamation-triangle">{{ __('The crests module is turned off, so players do not see the crests. You can still edit them here. Turn it on in Game settings → Modules.') }}</x-ui.callout>
    @endunless

    <div class="flex flex-col gap-3 rounded-2xl border border-ui-line bg-ui-surface p-3 sm:flex-row sm:items-center sm:p-4">
        <div class="w-full sm:w-72">
            <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search by name...')" clearable />
        </div>
        <x-ui.filter-pills model="filter" :value="$filter" :counts="['' => $this->stats['total'], 'user' => $this->stats['user']]"
            :options="['' => __('All'), 'user' => __('Changed by the player')]" />
    </div>

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-6">
        @forelse ($this->teams as $team)
            <button type="button" wire:click="edit({{ $team->id }})" wire:key="crest-{{ $team->id }}"
                class="flex flex-col items-center gap-2 rounded-2xl border border-ui-line bg-ui-surface p-3 text-center transition hover:border-club hover:shadow">
                {!! \App\Support\Crest::svg(Crests::of($team) ?? [], 56) !!}
                <span class="w-full truncate text-sm font-semibold">{{ $team->team_name ?: $team->name }}</span>
                @if ($team->crest_by_user_at)
                    <span class="rounded-full bg-purple-100 px-2 py-0.5 text-[11px] font-semibold text-purple-700 dark:bg-purple-500/15 dark:text-purple-300"
                        title="{{ $team->crest_by_user_at->format('Y-m-d H:i') }}">{{ __('Changed by the player') }} · {{ $team->crest_by_user_at->format('d.m') }}</span>
                @else
                    <span class="text-[11px] text-ui-muted">{{ __('Assigned') }}</span>
                @endif
            </button>
        @empty
            <x-ui.text class="col-span-full">{{ __('No teams found.') }}</x-ui.text>
        @endforelse
    </div>
    {{ $this->teams->links() }}

    <x-ui.modal name="crest-form" class="w-full md:w-[46rem] md:max-w-[46rem]" @close="$wire.set('editId', null)">
        @if ($editId)
            @php $editing = User::find($editId, ['id', 'name', 'team_name']); @endphp
            <x-ui.heading size="lg">{{ __('Crest') }} · {{ $editing?->team_name ?: $editing?->name }}</x-ui.heading>
            <livewire:pages::settings.crest-editor :user-id="$editId" :key="'crest-editor-' . $editId" />
        @endif
    </x-ui.modal>
</div>
