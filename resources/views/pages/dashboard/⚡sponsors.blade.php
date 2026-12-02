<?php

use App\Enums\CompetitionType;
use App\Enums\Permission;
use App\Models\Competition;
use App\Models\Season;
use App\Models\Sponsor;
use App\Support\Audit;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Sponsorzy rozgrywek: lista sponsorów (nazwa, adres, logo) i przypisanie sponsora do każdych rozgrywek
 * wybranego sezonu. Sponsor pokazuje się obok nazwy rozgrywek na stronie wyników. Podgląd: season-list,
 * zmiany: season-edit.
 */
new class extends Component {
    use WithFileUploads;

    #[Url(as: 'season', except: 0)]
    public int $seasonId = 0;

    // Formularz sponsora.
    public ?int $editId = null;
    public string $name = '';
    public string $label = ''; // napis przy logo, puste = „powered by”
    public string $url = '';
    public $logo = null;

    public ?int $deleteId = null;

    /** competition_id => sponsor_id ('' = brak) */
    public array $assigned = [];

    public function mount(): void
    {
        if (!Season::whereKey($this->seasonId)->exists()) {
            $this->seasonId = Season::current()?->id ?? (int) Season::orderByDesc('number')->value('id');
        }

        $this->loadAssigned();
    }

    public function render(): View
    {
        return $this->view()->title(__('Sponsors'));
    }

    public function updatedSeasonId(): void
    {
        unset($this->competitions);
        $this->loadAssigned();
    }

    private function loadAssigned(): void
    {
        $this->assigned = $this->competitions->mapWithKeys(fn($c) => [$c->id => (string) ($c->sponsor_id ?? '')])->all();
    }

    #[Computed]
    public function seasons()
    {
        return Season::orderByDesc('number')->get();
    }

    #[Computed]
    public function sponsors()
    {
        // Kliknięcia w blok partnera: łącznie i z ostatnich 30 dni.
        return Sponsor::withCount('competitions')
            ->withSum('clicks as clicks_total', 'clicks')
            ->withSum(['clicks as clicks_recent' => fn($q) => $q->where('day', '>=', now()->subDays(29)->toDateString())], 'clicks')
            ->orderBy('name')->get();
    }

    /** Rozgrywki sezonu w kolejności typów (ligi od Ekstraklasy). */
    #[Computed]
    public function competitions()
    {
        $order = array_map(fn($t) => $t->value, CompetitionType::cases());

        return Competition::where('season_id', $this->seasonId)->get()
            ->sortBy(fn($c) => [array_search($c->type->value, $order, true), $c->tier ?? 0])
            ->values();
    }

    /* ==================================================================
     | SPONSORZY
     * ================================================================*/

    public function openForm(?int $id = null): void
    {
        $this->authorizeEdit();
        $this->reset('editId', 'name', 'label', 'url', 'logo');
        $this->resetValidation();

        if ($id) {
            $sponsor = Sponsor::findOrFail($id);
            $this->editId = $sponsor->id;
            $this->name = $sponsor->name;
            $this->label = (string) $sponsor->label;
            $this->url = (string) $sponsor->url;
        }

        $this->dispatch('ui-sheet', name: 'sponsor-form');
    }

    public function save(): void
    {
        $this->authorizeEdit();

        $this->validate([
            'name' => ['required', 'string', 'max:100'],
            'label' => ['nullable', 'string', 'max:40'],
            'url' => ['nullable', 'url', 'max:255'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ], [], ['name' => __('Name'), 'label' => __('Label next to the logo'), 'url' => __('Website'), 'logo' => __('Logo')]);

        $sponsor = $this->editId ? Sponsor::findOrFail($this->editId) : new Sponsor();
        $old = $sponsor->only(['name', 'label', 'url']);
        $sponsor->fill(['name' => trim($this->name), 'label' => trim($this->label) ?: null, 'url' => $this->url ?: null]);

        if ($this->logo) {
            if ($sponsor->logo_path) {
                Storage::disk('public')->delete($sponsor->logo_path);
            }
            $sponsor->logo_path = $this->logo->store('sponsors', 'public');
        }

        $sponsor->save();
        Audit::log($this->editId ? 'sponsor.updated' : 'sponsor.created', null, $old, $sponsor->only(['name', 'label', 'url']), $sponsor->name);

        $this->dispatch('ui-sheet', name: 'sponsor-form', open: false);
        $this->reset('editId', 'name', 'label', 'url', 'logo');
        unset($this->sponsors);
        $this->dispatch('ui-toast', variant: 'success', text: __('Sponsor saved.'));
    }

    public function confirmDelete(int $id): void
    {
        $this->authorizeEdit();
        $this->deleteId = Sponsor::findOrFail($id)->id;

        $this->dispatch('ui-sheet', name: 'delete-sponsor');
    }

    public function delete(): void
    {
        $this->authorizeEdit();
        $sponsor = Sponsor::findOrFail((int) $this->deleteId);

        if ($sponsor->logo_path) {
            Storage::disk('public')->delete($sponsor->logo_path);
        }
        $sponsor->delete(); // rozgrywki tracą sponsora (nullOnDelete)

        Audit::log('sponsor.deleted', null, ['name' => $sponsor->name], [], $sponsor->name);

        $this->dispatch('ui-sheet', name: 'delete-sponsor', open: false);
        $this->reset('deleteId');
        unset($this->sponsors, $this->competitions);
        $this->loadAssigned();
    }

    /* ==================================================================
     | PRZYPISANIE DO ROZGRYWEK
     * ================================================================*/

    /** Wybór z listy zapisuje się od razu. */
    public function updatedAssigned(mixed $value, string $key): void
    {
        $this->authorizeEdit();

        $competition = Competition::where('season_id', $this->seasonId)->findOrFail((int) $key);
        $sponsorId = $value === '' || $value === null ? null : Sponsor::findOrFail((int) $value)->id;

        $old = $competition->sponsor?->name;
        $competition->update(['sponsor_id' => $sponsorId]);

        Audit::log('competition.sponsor', null, ['sponsor' => $old], ['sponsor' => $competition->fresh()->sponsor?->name], $competition->name);

        unset($this->sponsors);
        $this->dispatch('ui-toast', variant: 'success', text: __('Sponsor assigned.'));
    }

    private function authorizeEdit(): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    {{-- Baner (2.12.2026): sponsorzy, rozgrywki sezonu ze sponsorem i kliknięcia w blok partnera z 30 dni --}}
    @php
        $withSponsor = $this->competitions->whereNotNull('sponsor_id')->count();
        $clicks30 = (int) $this->sponsors->sum('clicks_recent');
        $best = $this->sponsors->sortByDesc('clicks_recent')->first();
    @endphp
    <x-admin-hero :title="__('Sponsors')" icon="megaphone" :subtitle="__('Sponsors of the competitions. Each competition of a season can have its own sponsor.')">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <x-admin-hero-stat :label="__('Sponsors')" :value="$this->sponsors->count()" />
            <x-admin-hero-stat :label="__('Competitions with a sponsor')" :value="$withSponsor . ' / ' . $this->competitions->count()"
                :percent="$this->competitions->count() ? $withSponsor * 100 / $this->competitions->count() : 0" />
            <x-admin-hero-stat :label="__('Clicks in 30 days')" :value="$clicks30" tone="good" />
            <x-admin-hero-stat :label="__('Most clicked')" :value="$best && $best->clicks_recent ? $best->name : '—'" class="[&_b]:truncate [&_b]:text-xl sm:[&_b]:text-2xl" />
        </div>
        @can(\App\Enums\Permission::SeasonEdit->value)
            <div>
                <button type="button" wire:click="openForm"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-(--club-accent) px-3 py-2 text-sm font-bold text-(--club-deep) transition hover:brightness-105">
                    <x-ui.icon name="plus" variant="mini" class="size-4" />{{ __('New sponsor') }}
                </button>
            </div>
        @endcan
    </x-admin-hero>

    <div class="grid gap-6 xl:grid-cols-[22rem_1fr]">
        {{-- Sponsorzy --}}
        <x-ui.card class="space-y-3 self-start">
            <x-ui.heading>{{ __('Sponsors') }} ({{ $this->sponsors->count() }})</x-ui.heading>
            @forelse ($this->sponsors as $sponsor)
                <div class="flex items-center gap-3" wire:key="sponsor-{{ $sponsor->id }}">
                    @if ($sponsor->logoUrl())
                        <img src="{{ $sponsor->logoUrl() }}" alt="" class="h-10 w-16 shrink-0 object-contain">
                    @else
                        <div class="flex h-10 w-16 shrink-0 items-center justify-center rounded bg-ui-raised text-xs text-zinc-400 ">{{ __('Logo') }}</div>
                    @endif
                    <div class="min-w-0 flex-1">
                        <div class="truncate text-sm font-medium">{{ $sponsor->name }}</div>
                        <div class="text-xs text-ui-muted">{{ trans_choice(':count competition|:count competitions', $sponsor->competitions_count, ['count' => $sponsor->competitions_count]) }}</div>
                        <div class="flex items-center gap-1 text-xs text-ui-muted" title="{{ __('Clicks on the partner block') }}">
                            <x-ui.icon name="arrow-trending-up" variant="micro" class="size-3.5" />
                            {{ __('Clicks: :total (last 30 days: :recent)', ['total' => (int) $sponsor->clicks_total, 'recent' => (int) $sponsor->clicks_recent]) }}
                        </div>
                    </div>
                    @can(\App\Enums\Permission::SeasonEdit->value)
                        <x-ui.btn size="xs" variant="ghost" icon="pencil" wire:click="openForm({{ $sponsor->id }})" :aria-label="__('Edit')" />
                        <x-ui.btn size="xs" variant="ghost" icon="trash" wire:click="confirmDelete({{ $sponsor->id }})" :aria-label="__('Delete')" />
                    @endcan
                </div>
            @empty
                <x-ui.text class="text-sm">{{ __('No sponsors yet.') }}</x-ui.text>
            @endforelse
        </x-ui.card>

        {{-- Przypisanie --}}
        <x-ui.card class="space-y-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <x-ui.heading>{{ __('Competitions of the season') }}</x-ui.heading>
                <div class="w-full sm:w-56">
                    <x-ui.select wire:model.live="seasonId" :label="__('Season')">
                        @foreach ($this->seasons as $option)
                            <x-ui.select.option :value="$option->id">{{ $option->title }}</x-ui.select.option>
                        @endforeach
                    </x-ui.select>
                </div>
            </div>

            @forelse ($this->competitions as $competition)
                <div class="flex flex-wrap items-center gap-3" wire:key="assign-{{ $competition->id }}">
                    <span class="min-w-0 flex-1 text-sm font-medium">{{ $competition->name ?: $competition->type->label() }}</span>
                    <div class="w-full sm:w-64">
                        <x-ui.select wire:model.live="assigned.{{ $competition->id }}" size="sm"
                            :disabled="! auth()->user()->can(\App\Enums\Permission::SeasonEdit->value)">
                            <x-ui.select.option value="">{{ __('No sponsor') }}</x-ui.select.option>
                            @foreach ($this->sponsors as $sponsor)
                                <x-ui.select.option :value="(string) $sponsor->id">{{ $sponsor->name }}</x-ui.select.option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </div>
            @empty
                <x-ui.text class="text-sm">{{ __('This season has no competitions yet.') }}</x-ui.text>
            @endforelse
        </x-ui.card>
    </div>

    <x-ui.modal name="sponsor-form" class="w-full md:w-[28rem]">
        <div class="space-y-4">
            <x-ui.heading size="lg">{{ $editId ? __('Edit sponsor') : __('New sponsor') }}</x-ui.heading>
            <x-ui.input wire:model="name" :label="__('Name')" />
            <x-ui.input wire:model="label" :label="__('Label next to the logo')" maxlength="40" list="sponsor-labels" placeholder="powered by" />
            @include('partials.sponsor-labels')
            <x-ui.input wire:model="url" type="url" :label="__('Website')" placeholder="https://" />
            <div class="space-y-2">
                <x-ui.label>{{ __('Logo') }}</x-ui.label>
                {{-- Edytor logo: kadr, kształt, usuwanie tła i kolorów --}}
                <x-ui.image-cropper model="logo" aspect="free" format="png" :width="600" :label="__('Choose logo')"
                    :current="$logo && ! $errors->has('logo') ? $logo->temporaryUrl() : ($editId ? \App\Models\Sponsor::find($editId)?->logoUrl() : null)" />
                <x-ui.error name="logo" />
            </div>
            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="primary" wire:click="save" wire:loading.attr="disabled">{{ __('Save') }}</x-ui.btn>
            </div>
        </div>
    </x-ui.modal>

    <x-ui.modal name="delete-sponsor" class="w-full md:w-[28rem]">
        <div class="space-y-4">
            <x-ui.heading size="lg">{{ __('Delete sponsor') }}</x-ui.heading>
            <x-ui.text>{{ __('Delete this sponsor? The competitions lose their sponsor.') }}</x-ui.text>
            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="danger" wire:click="delete">{{ __('Delete') }}</x-ui.btn>
            </div>
        </div>
    </x-ui.modal>
</div>
