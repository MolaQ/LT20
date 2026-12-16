<?php

use App\Enums\Permission;
use App\Models\CabinetPlaceholder;
use App\Support\Audit;
use App\Support\HallOfFame;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Gablota trofeów (Sezon → Gablota, 16.12.2026): trofeum zastępcze (CabinetPlaceholder) w gablocie drużyny bez trofeów,
 * np. pusta puszka „Zero tituli” przygaszona do 30%, znika przy pierwszym prawdziwym trofeum. Podgląd gabloty w trzech
 * stanach (bez trofeum, po sezonie, po dziesięciu sezonach) na telefonie i komputerze. Zdjęcia w tle gabloty wycofane.
 * Podgląd: season-list, zmiany: season-edit.
 */
new class extends Component {
    use WithFileUploads;

    /** Trofeum zastępcze: obrazek (z edytora, PNG 1:1), nazwa, podpis i włącznik. */
    public $standInIcon = null;

    public string $standInLabel = '';

    public string $standInNote = '';

    public bool $standInEnabled = true;

    public function mount(): void
    {
        $standIn = CabinetPlaceholder::settings();
        $this->standInLabel = $standIn->label;
        $this->standInNote = $standIn->note;
        $this->standInEnabled = $standIn->enabled;
    }

    public function render(): View
    {
        return $this->view()->title(__('Trophy cabinet'));
    }

    #[Computed]
    public function standIn(): CabinetPlaceholder
    {
        return CabinetPlaceholder::settings();
    }

    public function updatedStandInIcon(): void
    {
        $this->validate($this->standInRules(), [], ['standInIcon' => __('Icon')]);
    }

    /** Jak ikony pucharów: PNG, JPG albo WebP do 2 MB, kwadrat. */
    private function standInRules(): array
    {
        return ['standInIcon' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048', 'dimensions:ratio=1/1,min_width=64,min_height=64,max_width=2048,max_height=2048']];
    }

    public function saveStandIn(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);
        $this->validate($this->standInRules() + [
            'standInLabel' => ['required', 'string', 'max:60'],
            'standInNote' => ['nullable', 'string', 'max:60'],
        ], [], ['standInIcon' => __('Icon'), 'standInLabel' => __('Name'), 'standInNote' => __('Caption')]);

        $standIn = CabinetPlaceholder::query()->first() ?? new CabinetPlaceholder;
        $old = $standIn->path;
        if ($this->standInIcon) {
            $standIn->path = $this->standInIcon->store('trophies', 'public');
        }
        $standIn->fill(['label' => trim($this->standInLabel), 'note' => trim($this->standInNote), 'enabled' => $this->standInEnabled])->save();
        if ($this->standInIcon && $old) {
            Storage::disk('public')->delete($old);
        }
        Audit::log('cabinet.stand_in', null, [], ['name' => $standIn->label, 'enabled' => $standIn->enabled], __('Trophy cabinet'));

        $this->reset('standInIcon');
        unset($this->standIn);
        $this->dispatch('ui-toast', variant: 'success', text: __('Saved.'));
    }

    private function authorizeAbility(Permission $permission): void
    {
        abort_unless(auth()->user()?->can($permission->value), 403);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    @php
        $standIn = $this->standIn;
        $canEdit = auth()->user()?->can(\App\Enums\Permission::SeasonEdit->value);
        // Trzy stany gabloty do podglądu: bez trofeum (trofeum zastępcze), po sezonie, po dziesięciu sezonach dobrego typera.
        $names = HallOfFame::trophies();
        $icons = HallOfFame::iconUrls() + ($standIn->url() ? [CabinetPlaceholder::KEY => $standIn->url()] : []);
        $roman = fn (array $numbers) => array_map(fn ($n) => \App\Support\Roman::toRoman($n), $numbers);
        $trophy = fn (string $key, array $seasons) => ['key' => $key, 'label' => $names[$key] ?? $key, 'count' => count($seasons), 'seasons' => $roman($seasons)];
        $states = [
            'none' => [__('No trophies'), $standIn->url() && $standInEnabled ? [['key' => CabinetPlaceholder::KEY, 'label' => $standInLabel ?: $standIn->label, 'count' => 1, 'seasons' => [], 'note' => $standInNote, 'faded' => true]] : []],
            'season' => [__('After one season'), [$trophy('golden_boot', [3]), $trophy('fair_play', [3])]],
            'ten' => [__('After ten seasons'), [$trophy('legends', [8, 10]), $trophy('league_1', [4, 6, 7]), $trophy('cup', [2, 9]), $trophy('champions', [10]), $trophy('mvp', [3, 6, 7, 10]), $trophy('golden_ball', [5, 6, 9]), $trophy('golden_boot', [1, 7]), $trophy('golden_gloves', [4])]],
        ];
    @endphp
    <x-admin-hero :title="__('Trophy cabinet')" icon="trophy"
        :subtitle="__('The stand-in trophy shown in the cabinet of a team without trophies and a preview of team cabinets on a phone and a computer.')" />

    <div class="grid gap-6 xl:grid-cols-[22rem_minmax(0,1fr)] xl:items-start">
        {{-- Trofeum zastępcze: stoi w pustej gablocie, znika przy pierwszym prawdziwym trofeum --}}
        <x-ui.card class="space-y-3">
            <x-ui.heading size="lg">{{ __('Stand-in trophy') }}</x-ui.heading>
            <x-ui.text class="text-xs">{{ __('Shown in the cabinet of a team without trophies, dimmed to 30%. It disappears when the team wins its first trophy. Square PNG, best with a transparent background.') }}</x-ui.text>
            <x-ui.image-cropper model="standInIcon" aspect="1/1" format="png" :width="512"
                :current="$standInIcon && ! $errors->has('standInIcon') ? $standInIcon->temporaryUrl() : $standIn->url()" />
            <x-ui.error name="standInIcon" />
            <x-ui.input wire:model.live.debounce.400ms="standInLabel" :label="__('Name')" maxlength="60" placeholder="Zero tituli" />
            <x-ui.error name="standInLabel" />
            <x-ui.input wire:model.live.debounce.400ms="standInNote" :label="__('Caption instead of the season')" maxlength="60" placeholder="od zawsze" />
            <label class="flex items-center gap-2 text-sm font-medium">
                <input type="checkbox" wire:model.live="standInEnabled" class="size-4 rounded accent-(--club-primary)">
                {{ __('Show in empty cabinets') }}
            </label>
            @if ($canEdit)
                <x-ui.btn variant="primary" wire:click="saveStandIn" wire:loading.attr="disabled" class="w-full">{{ __('Save') }}</x-ui.btn>
            @endif
        </x-ui.card>

        {{-- Podgląd gabloty w trzech stanach, telefon i komputer --}}
        <x-ui.card class="space-y-4" x-data="{ demo: 'none' }">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <x-ui.heading size="lg">{{ __('Preview') }}</x-ui.heading>
                <div class="flex gap-1 rounded-full bg-ui-raised p-1 text-xs font-bold">
                    @foreach ($states as $stateKey => [$stateLabel])
                        <button type="button" x-on:click="demo = '{{ $stateKey }}'" x-bind:class="demo === '{{ $stateKey }}' ? 'bg-club text-club-ink' : 'text-ui-muted'" class="rounded-full px-3 py-1">{{ $stateLabel }}</button>
                    @endforeach
                </div>
            </div>
            <div class="flex flex-wrap items-start gap-4">
                @foreach ([['phone', __('Phone'), 390, 0.7, '!grid-cols-2'], ['desktop', __('Computer'), 1100, 0.5, '!grid-cols-4']] as [$frameKey, $frameLabel, $frameWidth, $frameScale, $cols])
                    <figure class="space-y-1.5" wire:key="frame-{{ $frameKey }}">
                        <figcaption class="text-xs font-bold text-ui-muted">{{ $frameLabel }} · {{ $frameWidth }} px</figcaption>
                        <div class="overflow-hidden rounded-2xl bg-ui-bg shadow-sm ring-1 ring-ui-line" style="width: {{ round($frameWidth * $frameScale) }}px">
                            <div class="origin-top-left p-3" style="width: {{ $frameWidth }}px; transform: scale({{ $frameScale }}); margin-bottom: calc(-1 * (1 - {{ $frameScale }}) * var(--fh, 0px))"
                                x-init="$nextTick(() => { const r = () => $el.style.setProperty('--fh', $el.offsetHeight + 'px'); r(); new ResizeObserver(r).observe($el) })">
                                @foreach ($states as $stateKey => [, $items])
                                    <div x-show="demo === '{{ $stateKey }}'" @if ($stateKey !== 'none') x-cloak @endif>
                                        <x-ui.card class="space-y-4">
                                            <div class="flex items-center justify-between gap-2">
                                                <x-ui.heading size="lg">{{ __('Trophy cabinet') }}</x-ui.heading>
                                                <x-ui.icon name="share" class="size-5 text-ui-muted" />
                                            </div>
                                            @if ($items === [])
                                                <x-ui.text>{{ __('No trophies yet.') }}</x-ui.text>
                                            @elseif ($stateKey === 'none')
                                                <x-trophy-cabinet :items="$items" :icons="$icons" :scales="[CabinetPlaceholder::KEY => 100]" class="!grid-cols-1 justify-items-center [&>div]:w-full [&>div]:max-w-56" />
                                            @else
                                                <x-trophy-cabinet :items="$items" :icons="$icons" :class="$cols" />
                                            @endif
                                        </x-ui.card>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </figure>
                @endforeach
            </div>
        </x-ui.card>
    </div>
</div>
