<?php

use App\Enums\Permission;
use App\Support\Audit;
use App\Support\Crests;
use App\Support\Modules;
use App\Support\PageCache;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/** Moduły gry (App\Support\Modules): przełączniki włączające i wyłączające całe funkcje, np. sparingi. */
new class extends Component {
    /** @var array<string, bool> */
    public array $enabled = [];

    public function mount(): void
    {
        $this->enabled = Modules::all();
    }

    public function render(): View
    {
        return $this->view()->title(__('Modules'));
    }

    public function updatedEnabled(mixed $value, string $module): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);

        $before = Modules::enabled($module);
        Modules::set($module, (bool) $value);
        if ($module === Modules::CRESTS) {
            // Herby od razu dla wszystkich, żeby pierwsze wyświetlenie tabeli nie losowało ich setkami naraz.
            if ($value) {
                Crests::fill();
            }
            PageCache::flush();
        }
        Audit::log('modules.toggled', null, [$module => $before], [$module => (bool) $value], __('Modules'));
        $this->enabled = Modules::all();
        $this->dispatch('ui-toast', variant: 'success', text: __('Settings saved.'));
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    {{-- Baner (2.12.2026): ile modułów jest włączonych --}}
    <x-admin-hero :title="__('Modules')" icon="squares-2x2" :subtitle="__('Turn whole game features on or off for all players.')">
        <div class="grid grid-cols-2 gap-3 sm:max-w-md">
            <x-admin-hero-stat :label="__('Turned on')" :value="count(array_filter($enabled)) . ' / ' . count($enabled)" :percent="count($enabled) ? count(array_filter($enabled)) * 100 / count($enabled) : 0" tone="good" />
            <x-admin-hero-stat :label="__('Turned off')" :value="count($enabled) - count(array_filter($enabled))" />
        </div>
    </x-admin-hero>

    @php $canEdit = auth()->user()->can(\App\Enums\Permission::SeasonEdit->value); @endphp

    <x-ui.card class="max-w-2xl space-y-4">
        @foreach (Modules::labels() as $module => [$label, $description])
            <x-ui.switch wire:model.live="enabled.{{ $module }}" :label="$label" :description="$description" :disabled="! $canEdit" wire:key="module-{{ $module }}" />
        @endforeach
    </x-ui.card>
</div>
