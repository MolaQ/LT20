<?php

use App\Enums\Permission;
use App\Support\Audit;
use App\Support\CompetitionColors;
use App\Support\HallOfFame;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Barwy rozgrywek (App\Support\CompetitionColors): tło (gradient z dwóch kolorów), akcent i tekst dla każdych
 * rozgrywek, z podglądem banera, odznaki i plakietki. Barwy służą banerom, odznakom i oznaczeniom zwycięzców.
 * Podgląd: season-list, zmiany: season-edit.
 */
new class extends Component {
    /** klucz => [bg1, bg2, accent, ink] */
    public array $colors = [];

    public function mount(): void
    {
        $this->colors = CompetitionColors::all();
    }

    public function render(): View
    {
        return $this->view()->title(__('Competition colours'));
    }

    #[Computed]
    public function icons(): array
    {
        return HallOfFame::iconUrls();
    }

    public function save(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $rules = [];
        foreach (array_keys(CompetitionColors::defaults()) as $key) {
            foreach (['bg1', 'bg2', 'accent', 'ink'] as $field) {
                $rules["colors.$key.$field"] = ['required', 'regex:/^#[0-9a-fA-F]{6}$/'];
            }
        }
        $this->validate($rules);

        $now = now();
        DB::table('competition_colors')->upsert(
            collect(array_keys(CompetitionColors::defaults()))->map(fn($key) => [
                'key' => $key,
                'bg1' => strtolower($this->colors[$key]['bg1']),
                'bg2' => strtolower($this->colors[$key]['bg2']),
                'accent' => strtolower($this->colors[$key]['accent']),
                'ink' => strtolower($this->colors[$key]['ink']),
                'created_at' => $now,
                'updated_at' => $now,
            ])->all(),
            ['key'],
            ['bg1', 'bg2', 'accent', 'ink', 'updated_at'],
        );
        CompetitionColors::flush();

        Audit::log('competition_colors.saved', null, [], [], __('Competition colours'));
        $this->dispatch('ui-toast', variant: 'success', text: __('Colours saved.'));
    }

    /**
     * Kolor wpisany z klawiatury (18.12.2026): „1d4ed8”, „#1D4ED8” albo skrót „#fff” zamieniamy na pełny zapis #rrggbb.
     * Niepoprawny wpis zostaje, a „Zapisz” pokaże błąd walidacji.
     */
    public function updatedColors(mixed $value, string $path): void
    {
        $hex = strtolower(ltrim(trim((string) $value), '#'));
        if (preg_match('/^[0-9a-f]{3}$/', $hex)) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        if (preg_match('/^[0-9a-f]{6}$/', $hex)) {
            data_set($this->colors, $path, '#'.$hex);
        }
    }

    /** Przywraca barwy domyślne jednych rozgrywek (zapis dopiero po „Zapisz”). */
    public function restore(string $key): void
    {
        abort_unless(isset(CompetitionColors::defaults()[$key]), 422);
        $this->colors[$key] = CompetitionColors::defaults()[$key];
    }

    private function authorizeAbility(Permission $permission): void
    {
        abort_unless(auth()->user()?->can($permission->value), 403);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    <x-admin-hero :title="__('Competition colours')" icon="swatch" :subtitle="__('Background gradient, accent and text colour of each competition, used in banners, badges and winner marks. Backgrounds without yellow, orange or red; gold only as an accent.')">
        @can(\App\Enums\Permission::SeasonEdit->value)
            <div><button type="button" wire:click="save" class="inline-flex items-center gap-1.5 rounded-xl bg-(--club-accent) px-3 py-2 text-sm font-bold text-(--club-deep) transition hover:brightness-105"><x-ui.icon name="check" variant="mini" class="size-4" />{{ __('Save') }}</button></div>
        @endcan
    </x-admin-hero>

    <div class="grid gap-4 lg:grid-cols-2">
        @foreach (\App\Support\CompetitionColors::editableLabels() as $key => $label)
            @php
                $c = $colors[$key] ?? \App\Support\CompetitionColors::defaults()[$key];
                $style = "--c-bg1: {$c['bg1']}; --c-bg2: {$c['bg2']}; --c-accent: {$c['accent']}; --c-ink: {$c['ink']};";
                $dashed = \App\Support\CompetitionColors::dashed($key) ? 'comp-dashed' : '';
            @endphp
            <x-ui.card class="space-y-3" wire:key="cc-{{ $key }}">
                {{-- Podgląd na żywo: baner z trofeum, odznaka i plakietka zwycięzcy --}}
                <div class="comp-banner {{ $dashed }} flex items-center gap-3 rounded-xl px-4 py-3" style="{{ $style }}">
                    <div class="comp-badge {{ $dashed }} relative z-10 flex size-12 shrink-0 items-center justify-center rounded-full">
                        @if (isset($this->icons[$key]))
                            <img src="{{ $this->icons[$key] }}" alt="" class="size-8 object-contain">
                        @else
                            <x-ui.icon name="trophy" class="size-6" />
                        @endif
                    </div>
                    <div class="relative z-10 min-w-0 flex-1">
                        <div class="comp-accent text-[11px] font-bold uppercase tracking-wider">{{ $label }} – {{ __('Season') }}</div>
                        <div class="truncate text-xl font-black">{{ $label }}</div>
                    </div>
                    <span class="comp-chip {{ $dashed }} relative z-10 rounded-full px-2 py-0.5 text-xs font-bold">{{ __('Winner') }}</span>
                </div>

                <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    @foreach (['bg1' => __('Background 1'), 'bg2' => __('Background 2'), 'accent' => __('Accent'), 'ink' => __('Text')] as $field => $fieldLabel)
                        <label class="flex flex-col gap-1 text-xs text-ui-muted">
                            {{ $fieldLabel }}
                            <span class="flex items-center gap-1.5">
                                <input type="color" wire:model.live="colors.{{ $key }}.{{ $field }}" id="cc-{{ $key }}-{{ $field }}"
                                    class="h-8 w-10 cursor-pointer rounded border border-zinc-300 bg-transparent p-0.5 dark:border-zinc-600">
                                {{-- Kod szesnastkowy z klawiatury (telefonowy próbnik kolorów nie ma pola na kod) --}}
                                <input type="text" wire:model.blur="colors.{{ $key }}.{{ $field }}" maxlength="7" spellcheck="false" autocomplete="off" inputmode="text"
                                    aria-label="{{ $fieldLabel }} (HEX)"
                                    class="h-8 w-[5.5rem] min-w-0 rounded border border-zinc-300 bg-ui-surface px-1.5 font-mono text-xs text-ui-ink uppercase dark:border-zinc-600">
                            </span>
                            @error("colors.$key.$field")
                                <span class="text-[11px] font-semibold text-red-600 dark:text-red-400">{{ __('Use the #RRGGBB format, e.g. #1D4ED8.') }}</span>
                            @enderror
                        </label>
                    @endforeach
                </div>

                <div class="flex justify-end">
                    <x-ui.btn size="xs" variant="ghost" icon="arrow-uturn-left" wire:click="restore('{{ $key }}')">{{ __('Restore default') }}</x-ui.btn>
                </div>
            </x-ui.card>
        @endforeach
    </div>
</div>
