<?php

use App\Actions\Seasons\AwardHallOfFame;
use App\Enums\Permission;
use App\Enums\SeasonStatus;
use App\Models\CabinetPlaceholder;
use App\Models\Season;
use App\Models\TrophyIcon;
use App\Support\Audit;
use App\Support\HallOfFame;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Ustawienia Hall of Fame (etap 14): wartości punktacji, ikony trofeów do gabloty i przeliczenie
 * zakończonych sezonów (np. po zmianie wartości). Podgląd z season-list, zmiany z season-edit.
 * Nowy wygląd (2.12.2026): baner z liczbami (sezony, przyznane trofea i punkty, ikony, lider), wartości różne
 * od domyślnych oznaczone kropką z podpowiedzią, wyszukiwarka trofeów.
 * Gablota (16.12.2026, wcześniej osobna strona panel/cabinet): trofeum zastępcze (CabinetPlaceholder) w gablocie
 * drużyny bez trofeów i podgląd gabloty w trzech stanach na telefonie i komputerze.
 */
new class extends Component {
    use WithFileUploads;

    /** klucz => wartość (tekst z formularza) */
    public array $values = [];

    /** Trofeum, którego ikonę wgrywamy w oknie. */
    public string $iconKey = '';

    public $icon = null;

    /** Wielkość pucharu w gablocie: klucz trofeum => procent (tekst z formularza). */
    public array $scales = [];

    /** Trofeum zastępcze: obrazek (z edytora, PNG 1:1), nazwa, podpis i włącznik. */
    public $standInIcon = null;

    public string $standInLabel = '';

    public string $standInNote = '';

    /** Wielkość trofeum zastępczego w gablocie (procent, tekst z formularza). */
    public string $standInScale = '100';

    public bool $standInEnabled = true;

    public function mount(): void
    {
        $this->values = array_map(fn($v) => (string) $v, HallOfFame::values());
        $this->scales = array_map(fn($v) => (string) $v, HallOfFame::trophyScales());

        $standIn = CabinetPlaceholder::settings();
        $this->standInLabel = $standIn->label;
        $this->standInNote = $standIn->note;
        $this->standInScale = (string) ($standIn->scale ?? 100);
        $this->standInEnabled = $standIn->enabled;
    }

    #[Computed]
    public function standIn(): CabinetPlaceholder
    {
        return CabinetPlaceholder::settings();
    }

    /**
     * Trzy stany gabloty do podglądu: bez trofeum (trofeum zastępcze z formularza), po sezonie, po dziesięciu sezonach.
     *
     * @return array<string, array{0: string, 1: list<array<string, mixed>>}>
     */
    public function cabinetStates(): array
    {
        $names = HallOfFame::trophies();
        $trophy = fn (string $key, array $seasons) => ['key' => $key, 'label' => $names[$key] ?? $key, 'count' => count($seasons),
            'seasons' => array_map(fn ($n) => \App\Support\Roman::toRoman($n), $seasons)];
        $hasImage = $this->standInIcon || $this->standIn->url();

        return [
            'none' => [__('No trophies'), $hasImage && $this->standInEnabled ? [['key' => CabinetPlaceholder::KEY, 'label' => $this->standInLabel ?: $this->standIn->label,
                'count' => 1, 'seasons' => [], 'note' => $this->standInNote, 'faded' => true]] : []],
            'season' => [__('After one season'), [$trophy('golden_boot', [3]), $trophy('fair_play', [3])]],
            'ten' => [__('After ten seasons'), [$trophy('legends', [8, 10]), $trophy('league_1', [4, 6, 7]), $trophy('cup', [2, 9]), $trophy('champions', [10]),
                $trophy('mvp', [3, 6, 7, 10]), $trophy('golden_ball', [5, 6, 9]), $trophy('golden_boot', [1, 7]), $trophy('golden_gloves', [4])]],
        ];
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
            'standInScale' => ['required', 'integer', 'min:'.HallOfFame::SCALE_MIN, 'max:'.HallOfFame::SCALE_MAX],
        ], [], ['standInIcon' => __('Icon'), 'standInLabel' => __('Name'), 'standInNote' => __('Caption'), 'standInScale' => __('Size in the cabinet')]);

        $standIn = CabinetPlaceholder::query()->first() ?? new CabinetPlaceholder;
        $old = $standIn->path;
        if ($this->standInIcon) {
            $standIn->path = $this->standInIcon->store('trophies', 'public');
        }
        $standIn->fill(['label' => trim($this->standInLabel), 'note' => trim($this->standInNote), 'scale' => (int) $this->standInScale, 'enabled' => $this->standInEnabled])->save();
        if ($this->standInIcon && $old) {
            Storage::disk('public')->delete($old);
        }
        Audit::log('cabinet.stand_in', null, [], ['name' => $standIn->label, 'enabled' => $standIn->enabled], __('Trophy cabinet'));

        $this->reset('standInIcon');
        unset($this->standIn);
        $this->dispatch('ui-toast', variant: 'success', text: __('Saved.'));
    }

    public function render(): View
    {
        return $this->view()->title(__('Hall of Fame'));
    }

    #[Computed]
    public function icons(): array
    {
        return HallOfFame::iconUrls();
    }

    #[Computed]
    public function finishedSeasons()
    {
        // Także sezon w trakcie: Hall of Fame liczy punkty za mecze na bieżąco.
        return Season::whereIn('status', [SeasonStatus::Active->value, SeasonStatus::Finished->value])->orderBy('number')->get();
    }

    /**
     * Liczby do banera: przyznane trofea i punkty, lider klasyfikacji (gracz).
     *
     * @return array{trophies: int, points: float, leader: ?string, leaderPoints: float}
     */
    #[Computed]
    public function summary(): array
    {
        $totals = DB::table('hall_of_fame_awards')->selectRaw('count(trophy) as trophies, coalesce(sum(points), 0) as points')->first();
        $leader = DB::table('hall_of_fame_awards')->whereNotNull('user_id')
            ->selectRaw('user_id, sum(points) as total')->groupBy('user_id')->orderByDesc('total')->first();
        $user = $leader ? \App\Models\User::find($leader->user_id) : null;

        return [
            'trophies' => (int) ($totals->trophies ?? 0),
            'points' => (float) ($totals->points ?? 0),
            'leader' => $user ? (string) ($user->team_name ?: $user->name) : null,
            'leaderPoints' => (float) ($leader->total ?? 0),
        ];
    }

    public function saveValues(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $rules = [];
        foreach (array_keys(HallOfFame::DEFAULTS) as $key) {
            $rules['values.' . $key] = ['required', 'numeric', 'min:0', 'max:100000'];
        }
        $this->validate($rules, [], collect(HallOfFame::groups())->collapse()->mapWithKeys(fn($label, $key) => ['values.' . $key => $label])->all());

        $before = HallOfFame::values();
        $now = now();

        DB::table('hall_of_fame_settings')->upsert(
            collect(HallOfFame::DEFAULTS)->keys()->map(fn($key) => [
                'key' => $key,
                'value' => round((float) $this->values[$key], 2),
                'created_at' => $now,
                'updated_at' => $now,
            ])->all(),
            ['key'],
            ['value', 'updated_at'],
        );

        HallOfFame::forget();
        $after = HallOfFame::values();

        $changed = array_keys(array_filter($after, fn($v, $k) => ($before[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        Audit::log('hall_of_fame.settings', null, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)), __('Hall of Fame'));

        $this->dispatch('ui-toast', variant: 'success', text: __('Point values saved. Recalculate the seasons to apply them.'));
    }

    public function resetValues(): void
    {
        $this->values = array_map(fn($v) => (string) $v, HallOfFame::DEFAULTS);
        $this->dispatch('ui-toast', text: __('Default values restored in the form. Save to keep them.'));
    }

    /** Zapis wielkości pucharów w gablocie (wiersze „scale:<klucz>” w hall_of_fame_settings). */
    public function saveScales(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $trophies = HallOfFame::trophies();
        $rules = [];
        foreach (array_keys($trophies) as $key) {
            $rules['scales.' . $key] = ['required', 'integer', 'min:' . HallOfFame::SCALE_MIN, 'max:' . HallOfFame::SCALE_MAX];
        }
        $this->validate($rules, [], collect($trophies)->mapWithKeys(fn($label, $key) => ['scales.' . $key => $label])->all());

        $before = HallOfFame::trophyScales();
        $now = now();

        DB::table('hall_of_fame_settings')->upsert(
            collect($trophies)->keys()->map(fn($key) => [
                'key' => HallOfFame::SCALE_PREFIX . $key,
                'value' => (int) $this->scales[$key],
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all(),
            ['key'],
            ['value', 'updated_at'],
        );

        HallOfFame::forget();
        $after = HallOfFame::trophyScales();

        $changed = array_keys(array_filter($after, fn($v, $k) => ($before[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        Audit::log('hall_of_fame.scales', null, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)), __('Hall of Fame'));

        $this->dispatch('ui-toast', variant: 'success', text: __('Trophy sizes saved.'));
    }

    public function resetScales(): void
    {
        $this->scales = collect(HallOfFame::trophies())->map(fn($label, $key) => (string) HallOfFame::defaultTrophyScale($key))->all();
        $this->resetValidation();
        $this->dispatch('ui-toast', text: __('Default values restored in the form. Save to keep them.'));
    }

    public function recalculate(AwardHallOfFame $action): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $count = 0;
        foreach ($this->finishedSeasons as $season) {
            $count += $action->handle($season);
        }

        unset($this->summary);
        Audit::log('hall_of_fame.recalculated', null, [], ['seasons' => $this->finishedSeasons->count(), 'awards' => $count], __('Hall of Fame'));

        $this->dispatch('ui-toast', variant: 'success', text: __('Hall of Fame recalculated: :seasons seasons.', ['seasons' => $this->finishedSeasons->count()]));
    }

    /**
     * Trofea pór roku (27.12.2026): to samo co polecenie „trophies:year-seasons” (przyznanie zaległych trofeów, wpis
     * w aktualnościach, push i mail do zdobywcy) dla serwerów bez dostępu do konsoli. Tabela niżej to YearSeasons::report.
     */
    public function settleYearSeasons(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $seasons = \App\Support\YearSeasons::settleEnded();
        unset($this->summary, $this->yearSeasons);
        Audit::log('hall_of_fame.year_seasons', null, [], ['seasons' => $seasons], __('Hall of Fame'));

        $this->dispatch('ui-toast', variant: 'success', text: __('Seasons of the year settled.'));
    }

    /** @return list<array{period: string, matchdays: int, ended: bool, winners: string, saved: bool}> */
    #[Computed]
    public function yearSeasons(): array
    {
        return \App\Support\YearSeasons::report();
    }

    public function openIcon(string $key): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);
        abort_unless(array_key_exists($key, HallOfFame::trophies()), 422);

        $this->iconKey = $key;
        $this->reset('icon');
        $this->resetValidation();

        $this->dispatch('ui-sheet', name: 'trophy-icon');
    }

    public function saveIcon(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);
        abort_unless(array_key_exists($this->iconKey, HallOfFame::trophies()), 422);

        $this->validate($this->iconRules(), [], ['icon' => __('Icon')]);

        $path = $this->icon->store('trophies', 'public');
        $old = TrophyIcon::where('key', $this->iconKey)->value('path');

        TrophyIcon::updateOrCreate(['key' => $this->iconKey], ['path' => $path]);

        if ($old) {
            Storage::disk('public')->delete($old);
        }

        Audit::log('hall_of_fame.icon', null, [], ['trophy' => HallOfFame::trophies()[$this->iconKey]], __('Hall of Fame'));

        $this->dispatch('ui-sheet', name: 'trophy-icon', open: false);
        $this->resetIcon();
        unset($this->icons);
        $this->dispatch('ui-toast', variant: 'success', text: __('Icon saved.'));
    }

    /** Sprawdzenie od razu po wybraniu pliku (podgląd pokazujemy tylko dla poprawnego obrazka). */
    public function updatedIcon(): void
    {
        $this->validate($this->iconRules(), [], ['icon' => __('Icon')]);
    }

    /** Jak logo sponsora: PNG, JPG albo WebP do 2 MB, kwadrat (SVG może zawierać skrypty). */
    private function iconRules(): array
    {
        return ['icon' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048', 'dimensions:ratio=1/1,min_width=64,min_height=64,max_width=2000,max_height=2000']];
    }

    public function removeIcon(string $key): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $icon = TrophyIcon::where('key', $key)->first();

        if ($icon) {
            Storage::disk('public')->delete($icon->path);
            $icon->delete();
        }

        unset($this->icons);
    }

    /** Przeciągnięcie trofeum na nową pozycję w kolejności gabloty (wire:sort, 16.12.2026). */
    public function sortTrophy(string $key, int $position): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);
        $order = array_values(array_filter(HallOfFame::trophyOrder(), fn (string $k) => $k !== $key));
        abort_unless(array_key_exists($key, HallOfFame::trophies()), 422);
        array_splice($order, max(0, min($position, count($order))), 0, [$key]);
        HallOfFame::saveTrophyOrder($order);
        Audit::log('hall_of_fame.settings', null, [], ['order' => implode(', ', array_slice($order, 0, 5)).'…'], __('Hall of Fame'));
    }

        public function resetIcon(): void
    {
        $this->reset('iconKey', 'icon');
    }

    private function authorizeAbility(Permission $permission): void
    {
        abort_unless(auth()->user()?->can($permission->value), 403);
    }
}; ?>

{{-- Zakładki (27.12.2026): ikony trofeów, gablota, punktacja i pory roku zamiast jednej długiej strony; zakładka w adresie (#gablota). --}}
<div class="flex h-full w-full flex-1 flex-col gap-6"
    x-data="{ tabs: ['trofea', 'gablota', 'punktacja', 'pory-roku'], tab: 'trofea', go(t) { this.tab = t; history.replaceState(null, '', '#' + t) } }"
    x-init="const h = location.hash.slice(1); if (tabs.includes(h)) tab = h">
    @php
        $summary = $this->summary;
        $trophyCount = count(\App\Support\HallOfFame::trophies());
    @endphp
    <x-admin-hero :title="__('Hall of Fame')" icon="star"
        :subtitle="__('Points for successes in finished seasons and the trophy icons shown in team cabinets.')">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <x-admin-hero-stat :label="__('Seasons counted')" :value="$this->finishedSeasons->count()" />
            <x-admin-hero-stat :label="__('Trophies awarded')" :value="number_format($summary['trophies'], 0, ',', ' ')" />
            <x-admin-hero-stat :label="__('Trophy icons')" :value="count($this->icons) . ' / ' . $trophyCount" :percent="count($this->icons) * 100 / max(1, $trophyCount)" />
            <x-admin-hero-stat :label="__('Leader')" :value="$summary['leader'] ?? '—'" class="[&_b]:truncate [&_b]:text-xl sm:[&_b]:text-2xl"
                :title="$summary['leader'] ? \App\Support\HallOfFame::format($summary['leaderPoints']) . ' ' . __('pts') : null" />
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('hall-of-fame') }}" target="_blank" class="inline-flex items-center gap-1.5 rounded-xl bg-white/10 px-3 py-2 text-sm font-semibold ring-1 ring-white/15 transition hover:bg-white/20">
                <x-ui.icon name="eye" variant="mini" class="size-4" />{{ __('Show ranking') }}
            </a>
            @can(\App\Enums\Permission::SeasonEdit->value)
                <button type="button" x-on:click="$dispatch('ui-sheet', { name: 'confirm-recalculate' })"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-(--club-accent) px-3 py-2 text-sm font-bold text-(--club-deep) transition hover:brightness-105">
                    <x-ui.icon name="arrow-path" variant="mini" class="size-4" />{{ __('Recalculate seasons') }} ({{ $this->finishedSeasons->count() }})
                </button>
            @endcan
        </div>
    </x-admin-hero>

    <div class="-mx-1 flex gap-1 overflow-x-auto px-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" role="tablist">
        @foreach (['trofea' => [__('Trophy icons'), 'trophy'], 'gablota' => [__('Trophy cabinet'), 'archive-box'], 'punktacja' => [__('Point values'), 'calculator'], 'pory-roku' => [__('Seasons of the year trophies'), 'calendar-days']] as $tabKey => [$tabLabel, $tabIcon])
            <button type="button" role="tab" x-on:click="go('{{ $tabKey }}')" :aria-selected="tab === '{{ $tabKey }}'"
                :class="tab === '{{ $tabKey }}' ? 'bg-club text-club-ink shadow-sm' : 'bg-ui-surface text-ui-ink ring-1 ring-ui-line hover:ring-club/50'"
                class="inline-flex shrink-0 items-center gap-1.5 rounded-xl px-3.5 py-2 text-sm font-bold whitespace-nowrap transition">
                <x-ui.icon :name="$tabIcon" variant="mini" class="size-4" />{{ $tabLabel }}
            </button>
        @endforeach
    </div>

    <div x-show="tab === 'pory-roku'" x-cloak class="flex flex-col gap-6">
    {{-- Trofea pór roku (27.12.2026): stan każdej pory roku i ręczne rozliczenie (bez konsoli na serwerze) --}}
    <x-ui.card class="space-y-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="space-y-1">
                <x-ui.heading size="lg">{{ __('Seasons of the year trophies') }}</x-ui.heading>
                <x-ui.text>{{ __('The most points for the tips in a season of the year. Settling awards the trophies of the seasons that ended, posts them in the game news and notifies the winners (push and e-mail). The schedule does it every night at 0:30.') }}</x-ui.text>
            </div>
            @can(\App\Enums\Permission::SeasonEdit->value)
                <x-ui.btn variant="primary" icon="arrow-path" wire:click="settleYearSeasons" wire:loading.attr="disabled">{{ __('Settle seasons of the year') }}</x-ui.btn>
            @endcan
        </div>
        @if ($this->yearSeasons === [])
            <x-ui.text>{{ __('No settled matchdays yet.') }}</x-ui.text>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-[11px] font-bold uppercase tracking-wider text-ui-muted">
                        <tr>
                            <th class="py-2 pe-3">{{ __('Season of the year') }}</th>
                            <th class="px-3 py-2 text-end">{{ __('Matchdays') }}</th>
                            <th class="px-3 py-2">{{ __('Leader / winner') }}</th>
                            <th class="px-3 py-2">{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach (array_reverse($this->yearSeasons) as $row)
                            <tr class="border-t border-ui-line" wire:key="year-season-{{ $loop->index }}">
                                <td class="py-2 pe-3 font-semibold">{{ $row['period'] }}</td>
                                <td class="px-3 py-2 text-end tabular-nums">{{ $row['matchdays'] }}</td>
                                <td class="px-3 py-2">{{ $row['winners'] }}</td>
                                <td class="px-3 py-2">
                                    @if (! $row['ended'])
                                        <span class="text-ui-muted">{{ __('In progress') }}</span>
                                    @elseif ($row['saved'])
                                        <span class="font-semibold text-emerald-600 dark:text-emerald-400">{{ __('Trophy awarded') }}</span>
                                    @elseif ($row['winners'] === '–')
                                        <span class="text-ui-muted">{{ __('No winner') }}</span>
                                    @else
                                        <span class="font-semibold text-amber-600 dark:text-amber-400">{{ __('Waiting for settling') }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.card>
    </div>

    <div x-show="tab === 'punktacja'" x-cloak class="flex flex-col gap-6">
    {{-- Punktacja --}}
    <x-ui.card class="space-y-6">
        <div class="space-y-1">
            <x-ui.heading size="lg">{{ __('Point values') }}</x-ui.heading>
            <x-ui.text>{{ __('Places 1-3, promotion and the top scorer are multiplied by the league multiplier. League matches give the same points in every league.') }}</x-ui.text>
        </div>

        @foreach (\App\Support\HallOfFame::groups() as $group => $fields)
            <div class="space-y-3" wire:key="group-{{ $loop->index }}">
                <x-ui.heading>{{ $group }}</x-ui.heading>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ($fields as $key => $label)
                        @php($default = \App\Support\HallOfFame::DEFAULTS[$key] ?? null)
                        {{-- Kropka: wartość inna niż domyślna (podpowiedź pokazuje domyślną) --}}
                        <div class="relative" wire:key="value-{{ $key }}" x-data="{ def: @js((string) $default) }">
                            <x-ui.input type="number" step="0.1" min="0" wire:model="values.{{ $key }}" :label="$label" />
                            <span x-show="$wire.values[@js($key)] !== undefined && Number($wire.values[@js($key)]) !== Number(def)" x-cloak
                                class="absolute end-1 top-1 size-2 rounded-full bg-(--club-accent) ring-2 ring-ui-surface" title="{{ __('Default') }}: {{ $default }}"></span>
                        </div>
                    @endforeach
                </div>
            </div>
        @endforeach

        @can(\App\Enums\Permission::SeasonEdit->value)
            <div class="flex flex-wrap gap-2">
                <x-ui.btn variant="primary" icon="check" wire:click="saveValues">{{ __('Save') }}</x-ui.btn>
                <x-ui.btn variant="ghost" wire:click="resetValues" wire:confirm="{{ __('Restore the default values? Your changes will be lost.') }}">{{ __('Restore defaults') }}</x-ui.btn>
            </div>
        @endcan
    </x-ui.card>
    </div>

    <div x-show="tab === 'trofea'" x-cloak class="flex flex-col gap-6">
    {{-- Ikony trofeów (wyszukiwarka po nazwie po stronie przeglądarki) --}}
    <x-ui.card class="space-y-4" x-data="{ tq: '' }">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="space-y-1">
                <x-ui.heading size="lg">{{ __('Trophy icons') }}</x-ui.heading>
                <x-ui.text>{{ __('Square PNG, JPG or WebP up to 2 MB. Without an icon the cabinet shows a default trophy.') }}</x-ui.text>
            </div>
            <div class="flex w-full flex-wrap gap-2 sm:w-auto">
                <div class="min-w-0 flex-1 sm:w-56 sm:flex-none">
                    <x-ui.input x-model="tq" icon="magnifying-glass" :placeholder="__('Find a trophy...')" :aria-label="__('Find a trophy')" />
                </div>
                <x-ui.btn icon="eye" href="#gablota">{{ __('Cabinet preview') }}</x-ui.btn>
            </div>
        </div>
        <x-ui.text>{{ __('Trophy size in the cabinet is a percentage of the shelf height (:min-:max%). The cabinet preview shows the values from the form before saving.', ['min' => \App\Support\HallOfFame::SCALE_MIN, 'max' => \App\Support\HallOfFame::SCALE_MAX]) }}</x-ui.text>

        {{-- Kolejność w gablotach drużyn (16.12.2026): przeciąganie za uchwyt, zapis od razu (HallOfFame::saveTrophyOrder) --}}
        <x-ui.text>{{ __('Drag the trophies by the handle to set their order in team cabinets. The order is saved right away.') }}</x-ui.text>
        @php($trophyNames = \App\Support\HallOfFame::trophies())
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3" @can(\App\Enums\Permission::SeasonEdit->value) wire:sort="sortTrophy" @endcan>
            @foreach (\App\Support\HallOfFame::trophyOrder() as $key)
                @php($label = $trophyNames[$key])
                <div class="{{ isset($this->icons[$key]) ? 'border-ui-line' : 'border-dashed border-ui-line' }} flex items-center gap-3 rounded-xl border bg-ui-surface p-3 transition hover:border-club/40"
                    x-show="tq.length < 2 || @js(mb_strtolower($label)).includes(tq.toLowerCase())"
                    wire:key="trophy-{{ $key }}" wire:sort:item="{{ $key }}">
                    @can(\App\Enums\Permission::SeasonEdit->value)
                        <span wire:sort:handle class="-ms-1 flex shrink-0 cursor-grab items-center text-ui-muted active:cursor-grabbing" title="{{ __('Drag to change the order') }}">
                            <x-ui.icon name="bars-3" variant="mini" class="size-4" />
                        </span>
                    @endcan
                    @if (isset($this->icons[$key]))
                        <img src="{{ $this->icons[$key] }}" alt="" class="size-10 shrink-0 rounded object-contain">
                    @else
                        <div class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-ui-raised">
                            <x-ui.icon name="trophy" class="size-5 text-amber-500" />
                        </div>
                    @endif

                    <span class="min-w-0 flex-1 text-sm">
                        {{ $label }}
                        {{-- Wielkość w gablocie (procent wysokości półki), regulowana; kropka = inna niż domyślna --}}
                        @php($defaultScale = \App\Support\HallOfFame::defaultTrophyScale($key))
                        <label class="mt-1 flex items-center gap-1.5 text-xs text-ui-muted">
                            {{ __('Size in the cabinet') }}
                            <input type="number" min="{{ \App\Support\HallOfFame::SCALE_MIN }}" max="{{ \App\Support\HallOfFame::SCALE_MAX }}" step="1"
                                wire:model.blur="scales.{{ $key }}" @cannot(\App\Enums\Permission::SeasonEdit->value) disabled @endcannot
                                class="w-16 rounded-md border border-ui-line bg-ui-surface px-1.5 py-0.5 text-xs tabular-nums">%
                            <span x-show="$wire.scales[@js($key)] !== undefined && Number($wire.scales[@js($key)]) !== {{ $defaultScale }}" x-cloak
                                class="size-2 rounded-full bg-(--club-accent)" title="{{ __('Default') }}: {{ $defaultScale }}%"></span>
                        </label>
                        @error('scales.' . $key)
                            <span class="block text-xs text-red-600">{{ $message }}</span>
                        @enderror
                    </span>

                    @can(\App\Enums\Permission::SeasonEdit->value)
                        <x-ui.btn size="xs" variant="ghost" icon="arrow-up-tray" wire:click="openIcon('{{ $key }}')"
                            :aria-label="__('Upload icon')" />
                        @if (isset($this->icons[$key]))
                            <x-ui.btn size="xs" variant="ghost" icon="x-mark" wire:click="removeIcon('{{ $key }}')"
                                :aria-label="__('Remove')" />
                        @endif
                    @endcan
                </div>
            @endforeach
        </div>

        @can(\App\Enums\Permission::SeasonEdit->value)
            <div class="flex flex-wrap gap-2">
                <x-ui.btn variant="primary" icon="check" wire:click="saveScales">{{ __('Save sizes') }}</x-ui.btn>
                <x-ui.btn variant="ghost" wire:click="resetScales" wire:confirm="{{ __('Restore the default sizes? Your changes will be lost.') }}">{{ __('Restore default sizes') }}</x-ui.btn>
            </div>
        @endcan
    </x-ui.card>
    </div>

    <div x-show="tab === 'gablota'" x-cloak class="flex flex-col gap-6">
    {{-- Gablota (16.12.2026, wcześniej osobna strona): trofeum zastępcze i podgląd gabloty w trzech stanach na telefonie
         i komputerze, z wielkościami pucharów z formularza powyżej (przed zapisem). --}}
    @php($cabStates = $this->cabinetStates())
    @php($cabIcons = $this->icons + ($standInIcon && ! $errors->has('standInIcon') ? [\App\Models\CabinetPlaceholder::KEY => $standInIcon->temporaryUrl()] : ($this->standIn->url() ? [\App\Models\CabinetPlaceholder::KEY => $this->standIn->url()] : [])))
    <div id="gablota" class="grid scroll-mt-20 gap-6 xl:grid-cols-[22rem_minmax(0,1fr)] xl:items-start">
        {{-- Trofeum zastępcze: stoi w pustej gablocie, znika przy pierwszym prawdziwym trofeum --}}
        <x-ui.card class="space-y-3">
            <x-ui.heading size="lg">{{ __('Stand-in trophy') }}</x-ui.heading>
            <x-ui.text class="text-xs">{{ __('Shown in the cabinet of a team without trophies. It disappears when the team wins its first trophy. Square PNG, best with a transparent background.') }}</x-ui.text>
            <x-ui.image-cropper model="standInIcon" aspect="1/1" format="png" :width="512"
                :current="$standInIcon && ! $errors->has('standInIcon') ? $standInIcon->temporaryUrl() : $this->standIn->url()" />
            <x-ui.error name="standInIcon" />
            <x-ui.input wire:model.live.debounce.400ms="standInLabel" :label="__('Name')" maxlength="60" placeholder="Zero tituli" />
            <x-ui.error name="standInLabel" />
            <x-ui.input wire:model.live.debounce.400ms="standInNote" :label="__('Caption instead of the season')" maxlength="60" placeholder="od zawsze" />
            <label class="flex items-center gap-2 text-sm font-medium">
                {{ __('Size in the cabinet') }}
                <input type="number" min="{{ \App\Support\HallOfFame::SCALE_MIN }}" max="{{ \App\Support\HallOfFame::SCALE_MAX }}" step="1"
                    wire:model.live.debounce.400ms="standInScale" @cannot(\App\Enums\Permission::SeasonEdit->value) disabled @endcannot
                    class="w-20 rounded-md border border-ui-line bg-ui-surface px-2 py-1 text-sm tabular-nums">%
            </label>
            <x-ui.error name="standInScale" />
            <label class="flex items-center gap-2 text-sm font-medium">
                <input type="checkbox" wire:model.live="standInEnabled" class="size-4 rounded accent-(--club-primary)">
                {{ __('Show in empty cabinets') }}
            </label>
            @can(\App\Enums\Permission::SeasonEdit->value)
                <x-ui.btn variant="primary" wire:click="saveStandIn" wire:loading.attr="disabled" class="w-full">{{ __('Save') }}</x-ui.btn>
            @endcan
        </x-ui.card>

        {{-- Podgląd gabloty w trzech stanach, telefon i komputer --}}
        <x-ui.card class="space-y-4" x-data="{ demo: 'none' }">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <x-ui.heading size="lg">{{ __('Cabinet preview') }}</x-ui.heading>
                <div class="flex gap-1 rounded-full bg-ui-raised p-1 text-xs font-bold">
                    @foreach ($cabStates as $stateKey => [$stateLabel])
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
                                @foreach ($cabStates as $stateKey => [, $items])
                                    <div x-show="demo === '{{ $stateKey }}'" @if ($stateKey !== 'none') x-cloak @endif>
                                        <x-ui.card class="space-y-4">
                                            <div class="flex items-center justify-between gap-2">
                                                <x-ui.heading size="lg">{{ __('Trophy cabinet') }}</x-ui.heading>
                                                <x-ui.icon name="share" class="size-5 text-ui-muted" />
                                            </div>
                                            @if ($items === [])
                                                <x-ui.text>{{ __('No trophies yet.') }}</x-ui.text>
                                            @elseif ($stateKey === 'none')
                                                <x-trophy-cabinet :items="$items" :icons="$cabIcons" :scales="[\App\Models\CabinetPlaceholder::KEY => $standInScale]" class="!grid-cols-1 justify-items-center [&>div]:w-full [&>div]:max-w-56" />
                                            @else
                                                <x-trophy-cabinet-sections :items="$items" :icons="$cabIcons" :scales="$scales" :class="$cols" />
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

    <x-ui.modal name="confirm-recalculate" class="w-full md:w-[28rem]">
        <div class="space-y-4">
            <x-ui.heading size="lg">{{ __('Recalculate seasons') }}</x-ui.heading>
            <x-ui.text>{{ __('Recalculate Hall of Fame for all finished seasons and the current one?') }}</x-ui.text>
            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="primary" wire:click="recalculate" x-on:click="$dispatch('ui-sheet', { name: 'confirm-recalculate', open: false })">
                    {{ __('Confirm') }}</x-ui.btn>
            </div>
        </div>
    </x-ui.modal>

    <x-ui.modal name="trophy-icon" class="w-full md:w-[28rem]" @close="$wire.resetIcon()">
        <div class="space-y-4">
            <x-ui.heading size="lg">{{ __('Upload icon') }}</x-ui.heading>
            <x-ui.text>{{ \App\Support\HallOfFame::trophies()[$iconKey] ?? '' }}</x-ui.text>

            {{-- Edytor ikony: kwadrat 1:1, usuwanie tła i kolorów --}}
            <x-ui.image-cropper model="icon" aspect="1/1" format="png" :width="512"
                :current="$icon && ! $errors->has('icon') ? $icon->temporaryUrl() : null" />
            <x-ui.error name="icon" />

            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="primary" wire:click="saveIcon" wire:loading.attr="disabled">{{ __('Save') }}</x-ui.btn>
            </div>
        </div>
    </x-ui.modal>
</div>
