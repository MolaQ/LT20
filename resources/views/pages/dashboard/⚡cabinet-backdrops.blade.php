<?php

use App\Enums\Permission;
use App\Models\CabinetBackdrop;
use App\Models\CabinetPlaceholder;
use App\Support\HallOfFame;
use App\Support\Audit;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Grafiki gabloty (Sezon → Grafiki gabloty, 16.12.2026): biblioteka zdjęć w tle gabloty trofeów na profilu drużyny
 * (App\Models\CabinetBackdrop). Wgrywanie (szeroka wersja i opcjonalnie pionowa na telefon), wybór grafiki dla pustej
 * gabloty i dla gabloty z trofeami, a dla każdej: punkt kadrowania, wysokość na telefonie i komputerze, przyciemnienie.
 * Podgląd na żywo w trzech ramkach (telefon, tablet, komputer) zmienia się od razu, zapis przyciskiem.
 * Trofeum zastępcze (16.12.2026, CabinetPlaceholder): przedmiot w gablocie drużyny bez trofeów (np. pusta puszka „Zero tituli”),
 * znika przy pierwszym prawdziwym trofeum. Podgląd w trzech stanach: bez trofeum, po jednym sezonie, po dziesięciu sezonach.
 * Podgląd: season-list, zmiany: season-edit.
 */
new class extends Component {
    use WithFileUploads;

    /** Nowa grafika: nazwa i plik. */
    public string $name = '';

    public $upload = null;

    /** Wersja pionowa na telefon dla wybranej grafiki. */
    public $mobileUpload = null;

    /** Edytowana grafika (podgląd). */
    public ?int $selected = null;

    /** Formularze wyglądu: id => {name, focus_x, focus_y, height_mobile, height_desktop, overlay}. */
    public array $forms = [];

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
        $this->loadForms();
        $this->selected = $this->backdrops->first()?->id;
    }

    public function render(): View
    {
        return $this->view()->title(__('Cabinet graphics'));
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, CabinetBackdrop> */
    #[Computed]
    public function backdrops()
    {
        return CabinetBackdrop::query()->orderByDesc('use_empty')->orderByDesc('use_full')->orderBy('name')->get();
    }

    private function loadForms(): void
    {
        $this->forms = $this->backdrops->mapWithKeys(fn (CabinetBackdrop $b) => [$b->id => ['name' => $b->name] + $b->look()])->all();
    }

    public function create(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);
        $this->validate([
            'name' => ['required', 'string', 'max:60'],
            'upload' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:8192', 'dimensions:min_width=800,min_height=400'],
        ], [], ['name' => __('Name'), 'upload' => __('Image')]);

        $backdrop = CabinetBackdrop::create(['name' => trim($this->name), 'path' => $this->upload->store('cabinet', 'public')]);
        Audit::log('cabinet.backdrop', null, [], ['name' => $backdrop->name, 'action' => 'created'], __('Cabinet graphics'));

        $this->reset('name', 'upload');
        unset($this->backdrops);
        $this->loadForms();
        $this->selected = $backdrop->id;
        $this->dispatch('ui-toast', variant: 'success', text: __('Graphic added.'));
    }

    public function select(int $id): void
    {
        $this->selected = isset($this->forms[$id]) ? $id : $this->selected;
        $this->reset('mobileUpload');
    }

    public function save(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);
        $backdrop = CabinetBackdrop::findOrFail($id);
        $this->validate([
            "forms.$id.name" => ['required', 'string', 'max:60'],
            "forms.$id.focus_x" => ['required', 'integer', 'between:0,100'],
            "forms.$id.focus_y" => ['required', 'integer', 'between:0,100'],
            "forms.$id.height_mobile" => ['required', 'integer', 'between:'.CabinetBackdrop::HEIGHT_MIN.','.CabinetBackdrop::HEIGHT_MAX],
            "forms.$id.height_desktop" => ['required', 'integer', 'between:'.CabinetBackdrop::HEIGHT_MIN.','.CabinetBackdrop::HEIGHT_MAX],
            "forms.$id.overlay" => ['required', 'integer', 'between:0,'.CabinetBackdrop::OVERLAY_MAX],
        ]);

        $old = ['name' => $backdrop->name] + $backdrop->look();
        $backdrop->update($this->forms[$id]);
        Audit::log('cabinet.backdrop', null, $old, ['name' => $backdrop->name] + $backdrop->look(), __('Cabinet graphics'));

        unset($this->backdrops);
        $this->dispatch('ui-toast', variant: 'success', text: __('Saved.'));
    }

    /** Grafika dla pustej gabloty ('empty') albo z trofeami ('full'); ponowne kliknięcie zdejmuje wybór. */
    public function assign(int $id, string $role): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);
        abort_unless(in_array($role, ['empty', 'full'], true), 422);
        $column = 'use_'.$role;
        $backdrop = CabinetBackdrop::findOrFail($id);
        $on = ! $backdrop->{$column};

        CabinetBackdrop::query()->where($column, true)->update([$column => false]);
        if ($on) {
            $backdrop->update([$column => true]);
        }
        Audit::log('cabinet.backdrop', null, [], ['name' => $backdrop->name, $column => $on], __('Cabinet graphics'));

        unset($this->backdrops);
    }

    public function updatedMobileUpload(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);
        $this->validate(['mobileUpload' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:8192', 'dimensions:min_width=400,min_height=400']], [], ['mobileUpload' => __('Image')]);
        $backdrop = CabinetBackdrop::findOrFail($this->selected);

        if ($backdrop->mobile_path) {
            Storage::disk('public')->delete($backdrop->mobile_path);
        }
        $backdrop->update(['mobile_path' => $this->mobileUpload->store('cabinet', 'public')]);

        $this->reset('mobileUpload');
        unset($this->backdrops);
        $this->dispatch('ui-toast', variant: 'success', text: __('Phone version saved.'));
    }

    public function removeMobile(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);
        $backdrop = CabinetBackdrop::findOrFail($id);
        if ($backdrop->mobile_path) {
            Storage::disk('public')->delete($backdrop->mobile_path);
            $backdrop->update(['mobile_path' => null]);
        }
        unset($this->backdrops);
    }

    public function delete(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);
        $backdrop = CabinetBackdrop::findOrFail($id);
        Storage::disk('public')->delete(array_filter([$backdrop->path, $backdrop->mobile_path]));
        Audit::log('cabinet.backdrop', null, ['name' => $backdrop->name], ['action' => 'deleted'], __('Cabinet graphics'));
        $backdrop->delete();

        unset($this->backdrops);
        $this->loadForms();
        $this->selected = $this->backdrops->first()?->id;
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
        Audit::log('cabinet.backdrop', null, [], ['stand_in' => $standIn->label, 'enabled' => $standIn->enabled], __('Cabinet graphics'));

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
        $backdrops = $this->backdrops;
        $current = $backdrops->firstWhere('id', $selected);
        $canEdit = auth()->user()?->can(\App\Enums\Permission::SeasonEdit->value);
    @endphp
    <x-admin-hero :title="__('Cabinet graphics')" icon="photo"
        :subtitle="__('Photos behind the trophy cabinet on team profiles: one for an empty cabinet and one for a cabinet with trophies. Set the framing, height and darkening and check the preview on a phone, tablet and computer.')">
        <div class="grid grid-cols-3 gap-3">
            <x-admin-hero-stat :label="__('Graphics')" :value="$backdrops->count()" />
            <x-admin-hero-stat :label="__('Empty cabinet')" :value="$backdrops->firstWhere('use_empty', true)?->name ?? '—'" class="[&_b]:truncate [&_b]:text-lg" />
            <x-admin-hero-stat :label="__('Cabinet with trophies')" :value="$backdrops->firstWhere('use_full', true)?->name ?? '—'" class="[&_b]:truncate [&_b]:text-lg" />
        </div>
    </x-admin-hero>

    <div class="grid gap-6 xl:grid-cols-[22rem_minmax(0,1fr)] xl:items-start">
        {{-- Biblioteka: lista grafik, przypisanie do pustej / pełnej gabloty, dodawanie nowej --}}
        <div class="space-y-4">
            <x-ui.card class="space-y-3">
                <x-ui.heading size="lg">{{ __('Library') }}</x-ui.heading>
                @forelse ($backdrops as $b)
                    <div wire:key="bd-{{ $b->id }}" @class(['overflow-hidden rounded-xl border transition', 'border-club ring-2 ring-club/30' => $selected === $b->id, 'border-ui-line hover:border-club/40' => $selected !== $b->id])>
                        <button type="button" wire:click="select({{ $b->id }})" class="relative block aspect-[16/7] w-full bg-zinc-900">
                            <img src="{{ $b->url() }}" alt="" class="size-full object-cover" style="object-position: {{ $b->focus_x }}% {{ $b->focus_y }}%">
                            <span class="absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/70 to-transparent px-3 pb-2 pt-6 text-left text-sm font-bold text-white">{{ $b->name }}</span>
                        </button>
                        <div class="flex flex-wrap gap-1.5 p-2 text-xs font-bold">
                            @foreach (['empty' => [__('Empty cabinet'), $b->use_empty], 'full' => [__('With trophies'), $b->use_full]] as $role => [$roleLabel, $roleOn])
                                <button type="button" wire:click="assign({{ $b->id }}, '{{ $role }}')" @disabled(! $canEdit)
                                    @class(['inline-flex items-center gap-1 rounded-full px-2.5 py-1 transition', 'bg-club text-club-ink' => $roleOn, 'bg-ui-raised text-ui-muted hover:text-ui-ink' => ! $roleOn])>
                                    <x-ui.icon :name="$roleOn ? 'check-circle' : 'plus-circle'" variant="micro" class="size-3.5" />{{ $roleLabel }}
                                </button>
                            @endforeach
                            @if ($b->mobile_path)
                                <span class="inline-flex items-center gap-1 rounded-full bg-ui-raised px-2.5 py-1 text-ui-muted"><x-ui.icon name="device-phone-mobile" variant="micro" class="size-3.5" />{{ __('Phone version') }}</span>
                            @endif
                        </div>
                    </div>
                @empty
                    <x-ui.text>{{ __('No graphics yet. Add the first one below.') }}</x-ui.text>
                @endforelse
            </x-ui.card>

            @if ($canEdit)
                <x-ui.card class="space-y-3">
                    <x-ui.heading>{{ __('Add a graphic') }}</x-ui.heading>
                    <x-ui.input wire:model="name" :label="__('Name')" maxlength="60" :placeholder="__('e.g. Empty cabinet with a tin can')" />
                    <label class="flex cursor-pointer items-center gap-2 rounded-xl border border-dashed border-ui-line px-3 py-2.5 text-sm text-ui-muted hover:border-club/50">
                        <x-ui.icon name="photo" class="size-5" />
                        <span class="min-w-0 flex-1 truncate">{{ $upload ? $upload->getClientOriginalName() : __('Choose an image') }}</span>
                        <span class="shrink-0 text-xs">{{ __('wide, e.g. 16:9, max 8 MB') }}</span>
                        <input type="file" wire:model="upload" accept="image/png,image/jpeg,image/webp" class="sr-only">
                    </label>
                    <div wire:loading wire:target="upload" class="text-xs text-ui-muted">{{ __('Uploading...') }}</div>
                    <x-ui.error name="upload" />
                    <x-ui.error name="name" />
                    <x-ui.btn variant="primary" wire:click="create" wire:loading.attr="disabled" class="w-full">{{ __('Add') }}</x-ui.btn>
                </x-ui.card>
            @endif

            {{-- Trofeum zastępcze: stoi w pustej gablocie, znika przy pierwszym prawdziwym trofeum --}}
            @php $standIn = $this->standIn; @endphp
            <x-ui.card class="space-y-3">
                <x-ui.heading>{{ __('Stand-in trophy') }}</x-ui.heading>
                <x-ui.text class="text-xs">{{ __('Shown in the cabinet of a team without trophies, like a real trophy. It disappears when the team wins its first trophy. Square PNG, best with a transparent background.') }}</x-ui.text>
                <x-ui.image-cropper model="standInIcon" aspect="1/1" format="png" :width="512"
                    :current="$standInIcon && ! $errors->has('standInIcon') ? $standInIcon->temporaryUrl() : $standIn->url()" />
                <x-ui.error name="standInIcon" />
                <x-ui.input wire:model="standInLabel" :label="__('Name')" maxlength="60" placeholder="Zero tituli" />
                <x-ui.error name="standInLabel" />
                <x-ui.input wire:model="standInNote" :label="__('Caption instead of the season')" maxlength="60" placeholder="od zawsze" />
                <label class="flex items-center gap-2 text-sm font-medium">
                    <input type="checkbox" wire:model="standInEnabled" class="size-4 rounded accent-(--club-primary)">
                    {{ __('Show in empty cabinets') }}
                </label>
                @if ($canEdit)
                    <x-ui.btn variant="primary" wire:click="saveStandIn" wire:loading.attr="disabled" class="w-full">{{ __('Save') }}</x-ui.btn>
                @endif
            </x-ui.card>
        </div>

        {{-- Wybrana grafika: ustawienia i podgląd na żywo w trzech ramkach --}}
        @if ($current && isset($forms[$current->id]))
            @php $fid = $current->id; @endphp
            <x-ui.card class="space-y-5" wire:key="edit-{{ $fid }}">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <x-ui.heading size="lg">{{ $current->name }}</x-ui.heading>
                    @if ($canEdit)
                        <div class="flex gap-2">
                            <x-ui.btn variant="ghost" size="sm" wire:click="delete({{ $fid }})" wire:confirm="{{ __('Delete this graphic?') }}">{{ __('Delete') }}</x-ui.btn>
                            <x-ui.btn variant="primary" size="sm" wire:click="save({{ $fid }})">{{ __('Save') }}</x-ui.btn>
                        </div>
                    @endif
                </div>

                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <x-ui.input wire:model="forms.{{ $fid }}.name" :label="__('Name')" maxlength="60" />
                    @foreach ([
                        'focus_x' => [__('Framing: left – right'), 0, 100, '%'],
                        'focus_y' => [__('Framing: top – bottom'), 0, 100, '%'],
                        'height_mobile' => [__('Height on a phone'), \App\Models\CabinetBackdrop::HEIGHT_MIN, \App\Models\CabinetBackdrop::HEIGHT_MAX, 'px'],
                        'height_desktop' => [__('Height on a tablet and computer'), \App\Models\CabinetBackdrop::HEIGHT_MIN, \App\Models\CabinetBackdrop::HEIGHT_MAX, 'px'],
                        'overlay' => [__('Darkening'), 0, \App\Models\CabinetBackdrop::OVERLAY_MAX, '%'],
                    ] as $field => [$fieldLabel, $min, $max, $unit])
                        <label class="block space-y-1.5 text-sm font-medium">
                            <span class="flex items-center justify-between">{{ $fieldLabel }} <b class="tabular-nums text-club" x-text="$wire.forms[{{ $fid }}].{{ $field }} + ' {{ $unit }}'"></b></span>
                            <input type="range" min="{{ $min }}" max="{{ $max }}" step="1" wire:model="forms.{{ $fid }}.{{ $field }}" class="w-full accent-(--club-primary)">
                        </label>
                    @endforeach
                    @foreach ($errors->get('forms.'.$fid.'.*') as $fieldErrors)
                        <p class="text-sm text-red-600 sm:col-span-2 lg:col-span-3">{{ implode(' ', $fieldErrors) }}</p>
                    @endforeach
                </div>

                {{-- Wersja pionowa na telefon (opcjonalnie) --}}
                <div class="flex flex-wrap items-center gap-3 rounded-xl bg-ui-raised/60 p-3 text-sm">
                    <x-ui.icon name="device-phone-mobile" class="size-5 text-ui-muted" />
                    <span class="min-w-0 flex-1">{{ $current->mobile_path ? __('Phone version added (portrait, used on screens up to 640 px).') : __('Optional portrait version for phones, e.g. 4:5. Without it the wide image is cropped.') }}</span>
                    @if ($canEdit)
                        <label class="cursor-pointer rounded-full bg-ui-surface px-3 py-1 text-xs font-bold shadow-sm hover:text-club">
                            {{ $current->mobile_path ? __('Replace') : __('Add') }}
                            <input type="file" wire:model="mobileUpload" accept="image/png,image/jpeg,image/webp" class="sr-only">
                        </label>
                        @if ($current->mobile_path)
                            <button type="button" wire:click="removeMobile({{ $fid }})" class="text-xs font-bold text-ui-muted hover:text-red-600">{{ __('Remove') }}</button>
                        @endif
                    @endif
                    <x-ui.error name="mobileUpload" />
                </div>

                {{-- Podgląd na żywo: prawdziwe szerokości ekranów pomniejszone do ramki --}}
                @php
                    $frames = [
                        ['phone', __('Phone'), 390, 0.62, true],
                        ['tablet', __('Tablet'), 820, 0.42, false],
                        ['desktop', __('Computer'), 1100, 0.42, false],
                    ];
                    // Trzy stany gabloty: bez trofeum (trofeum zastępcze), po jednym sezonie, po dziesięciu sezonach dobrego typera.
                    $names = HallOfFame::trophies();
                    $previewIcons = HallOfFame::iconUrls() + ($standIn->url() ? [CabinetPlaceholder::KEY => $standIn->url()] : []);
                    $seasons = fn (int $n) => array_map(fn ($y) => ($y - 1).'/'.substr((string) $y, 2), range(2026 - $n + 1, 2026));
                    $trophy = fn (string $key, int $count) => ['key' => $key, 'label' => $names[$key] ?? $key, 'count' => $count, 'seasons' => array_slice($seasons(10), -$count)];
                    $states = [
                        'none' => $standIn->url() && $standInEnabled ? [['key' => CabinetPlaceholder::KEY, 'label' => $standInLabel ?: $standIn->label, 'count' => 1, 'seasons' => array_filter([$standInNote])]] : [],
                        'season' => [$trophy('golden_boot', 1), $trophy('fair_play', 1)],
                        'ten' => [$trophy('legends', 2), $trophy('league_1', 3), $trophy('cup', 2), $trophy('champions', 1), $trophy('mvp', 4), $trophy('golden_ball', 3), $trophy('golden_boot', 2), $trophy('golden_gloves', 1)],
                    ];
                    $wide = $current->url();
                    $tall = $current->mobileUrl() ?? $wide;
                @endphp
                <div x-data="{ demo: 'none' }" class="space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <x-ui.heading>{{ __('Preview') }}</x-ui.heading>
                        <div class="flex gap-1 rounded-full bg-ui-raised p-1 text-xs font-bold">
                            @foreach (['none' => __('No trophies'), 'season' => __('After one season'), 'ten' => __('After ten seasons')] as $demoKey => $demoLabel)
                                <button type="button" x-on:click="demo = '{{ $demoKey }}'" x-bind:class="demo === '{{ $demoKey }}' ? 'bg-club text-club-ink' : 'text-ui-muted'" class="rounded-full px-3 py-1">{{ $demoLabel }}</button>
                            @endforeach
                        </div>
                    </div>
                    <x-ui.text class="text-xs">{{ __('The empty cabinet uses the graphic marked “Empty cabinet”, the others the one marked “With trophies”; the preview shows the graphic selected on the left in all three.') }}</x-ui.text>
                    <div class="flex flex-wrap items-start gap-4">
                        @foreach ($frames as [$frameKey, $frameLabel, $frameWidth, $frameScale, $isPhone])
                            <figure class="space-y-1.5" wire:key="frame-{{ $fid }}-{{ $frameKey }}">
                                <figcaption class="text-xs font-bold text-ui-muted">{{ $frameLabel }} · {{ $frameWidth }} px</figcaption>
                                <div class="overflow-hidden rounded-xl border-4 border-zinc-800 bg-ui-bg" style="width: {{ round($frameWidth * $frameScale) }}px">
                                    <div class="origin-top-left p-3" style="width: {{ $frameWidth }}px; transform: scale({{ $frameScale }}); margin-bottom: calc(-1 * (1 - {{ $frameScale }}) * var(--fh, 0px))"
                                        x-data x-init="$nextTick(() => { const r = () => $el.style.setProperty('--fh', $el.offsetHeight + 'px'); r(); new ResizeObserver(r).observe($el) })">
                                        <div class="relative isolate flex flex-col overflow-hidden rounded-2xl bg-zinc-900 text-white"
                                            x-bind:style="'min-height:' + $wire.forms[{{ $fid }}].{{ $isPhone ? 'height_mobile' : 'height_desktop' }} + 'px'">
                                            <img src="{{ $isPhone ? $tall : $wide }}" alt="" class="absolute inset-0 -z-10 size-full object-cover"
                                                x-bind:style="'object-position:' + $wire.forms[{{ $fid }}].focus_x + '% ' + $wire.forms[{{ $fid }}].focus_y + '%'">
                                            <div class="absolute inset-0 -z-10" x-bind:style="(o => 'background: linear-gradient(to top, rgb(0 0 0 / ' + o + '), rgb(0 0 0 / ' + (o * 0.35) + '))')($wire.forms[{{ $fid }}].overlay / 100)"></div>
                                            <div class="flex items-center justify-between p-4 sm:p-5">
                                                <span class="text-lg font-bold drop-shadow">{{ __('Trophy cabinet') }}</span>
                                                <x-ui.icon name="share" class="size-5 opacity-80" />
                                            </div>
                                            @foreach ($states as $demoKey => $demoItems)
                                                <div x-show="demo === '{{ $demoKey }}'" @if ($demoKey !== 'none') x-cloak @endif class="mt-auto p-4 pt-0 sm:p-5 sm:pt-0">
                                                    @if ($demoItems === [])
                                                        <p class="text-sm font-semibold text-white/90 drop-shadow">{{ __('No trophies yet.') }}</p>
                                                    @else
                                                        <x-trophy-cabinet :items="$demoItems" :icons="$previewIcons" :scales="[CabinetPlaceholder::KEY => 100]" glass :class="$demoKey === 'none' ? '!grid-cols-1 justify-items-center [&>div]:w-full [&>div]:max-w-56' : ($isPhone ? '!grid-cols-2' : '!grid-cols-4')" />
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                            </figure>
                        @endforeach
                    </div>
                    <x-ui.text class="text-xs">{{ __('The preview changes as you move the sliders. Save to show the changes on team profiles.') }}</x-ui.text>
                </div>
            </x-ui.card>
        @endif
    </div>
</div>
