<?php

use App\Enums\Permission;
use App\Models\Bot;
use App\Support\Audit;
use App\Support\BotNames;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Boty: pula 512 zespołów bez właścicieli. Admin zmienia nazwy wyświetlane w tabelach.
 * Domyślne nazwy pochodzą z App\Support\BotNames (BotsSeeder).
 * Uprawnienia: podgląd season-list, zmiana nazwy season-edit.
 * Nowy wygląd (2.12.2026): baner z liczbami, filtr (wszystkie, ze zmienioną nazwą, pauzujące) i zmiana nazwy
 * wprost w wierszu: pole zapisuje się samo po wyjściu z niego (renameInline), ołówek otwiera dotychczasowe okno.
 * Sortowalna tabela (14.12.2026): numer, nazwa, miejsce na liście sezonu (z ligą), punkty w Galerii sław i stan
 * (gra albo pauzuje od…), herb przy nazwie.
 */
new class extends Component {
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    // Filtr: '' wszystkie, 'renamed' ze zmienioną nazwą, 'resting' pauzujące (poza 512 miejscami listy).
    #[Url(as: 'filter', except: '')]
    public string $filter = '';

    #[Url(except: 'slot')]
    public string $sort = 'slot';

    #[Url(except: 'asc')]
    public string $dir = 'asc';

    private const SORTS = ['slot', 'name', 'position', 'fame', 'status'];

    public function sortBy(string $column): void
    {
        if (! in_array($column, self::SORTS, true)) {
            return;
        }
        // Punkty w Galerii sław od razu od największych, reszta rosnąco.
        $this->dir = $this->sort === $column ? ($this->dir === 'asc' ? 'desc' : 'asc') : ($column === 'fame' ? 'desc' : 'asc');
        $this->sort = $column;
        $this->resetPage('botsPage');
    }

    // --- formularz zmiany nazwy ---
    public ?int $botId = null;
    public int $botSlot = 0;
    public string $name = '';

    public function render(): View
    {
        return $this->view()->title(__('Bots'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage('botsPage');
    }

    /* ==================================================================
     | DANE DO WIDOKU
     * ================================================================*/

    /** Liczba botów w bazie i ile ma zmienioną nazwę. */
    #[Computed]
    public function stats(): array
    {
        $bots = Bot::get(['id', 'sort_order', 'name', 'is_active']);
        $season = \App\Models\Season::current();

        return [
            'total' => $bots->count(),
            'renamed' => $bots->filter(fn(Bot $bot) => $bot->isRenamed())->count(),
            'renamedIds' => $bots->filter(fn(Bot $bot) => $bot->isRenamed())->pluck('id')->all(),
            'resting' => $bots->where('is_active', false)->count(),
            'onList' => $season ? \App\Models\SeasonTeam::where('season_id', $season->id)->whereNotNull('bot_id')->count() : 0,
        ];
    }

    #[Computed]
    public function bots()
    {
        $seasonId = \App\Models\Season::current()?->id ?? 0;
        $dir = $this->dir === 'desc' ? 'desc' : 'asc';

        $query = Bot::query()
            ->select('bots.*')
            ->addSelect(['list_position' => \App\Models\SeasonTeam::select('position')->whereColumn('bot_id', 'bots.id')->where('season_id', $seasonId)->limit(1)])
            ->addSelect(['fame_points' => \App\Models\HallOfFameAward::selectRaw('coalesce(sum(points), 0)')->whereColumn('bot_id', 'bots.id')])
            ->when($this->search !== '', fn($q) => $q->where('name', 'like', '%' . $this->search . '%'))
            ->when($this->filter === 'renamed', fn($q) => $q->whereIn('id', $this->stats['renamedIds']))
            ->when($this->filter === 'resting', fn($q) => $q->where('is_active', false));

        match ($this->sort) {
            'name' => $query->orderBy('name', $dir),
            // Boty spoza listy zawsze na końcu.
            'position' => $query->orderByRaw('list_position is null')->orderBy('list_position', $dir),
            'fame' => $query->orderBy('fame_points', $dir),
            // Grające najpierw (albo pauzujące, malejąco), pauzujące od najdłużej czekającego.
            'status' => $query->orderBy('is_active', $dir === 'asc' ? 'desc' : 'asc')->orderBy('waiting_since'),
            default => $query->orderBy('sort_order', $dir),
        };

        return $query->orderBy('sort_order')->paginate(25, pageName: 'botsPage');
    }

    /* ==================================================================
     | ZMIANA NAZWY
     * ================================================================*/

    public function edit(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $bot = Bot::findOrFail($id);

        $this->botId = $bot->id;
        $this->botSlot = $bot->sort_order;
        $this->name = $bot->name;
        $this->resetValidation();

        $this->dispatch('ui-sheet', name: 'bot-form');
    }

    protected function rules(): array
    {
        return [
            // Wspólne reguły z propozycjami nazw od graczy (BotNames::rules).
            'name' => BotNames::rules($this->botId),
        ];
    }

    protected function validationAttributes(): array
    {
        return ['name' => __('Bot name')];
    }

    public function save(): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $bot = Bot::findOrFail($this->botId);

        $this->name = Str::squish($this->name);
        $this->validate();

        $this->rename($bot, $this->name);

        $this->dispatch('ui-sheet', name: 'bot-form', open: false);
        $this->resetForm();

        $this->dispatch('ui-toast', text: __('Bot name saved.'), variant: 'success');
    }

    public function updatedFilter(): void
    {
        $this->resetPage('botsPage');
    }

    /** Zmiana nazwy wprost w wierszu (zapis po wyjściu z pola); false, gdy nazwa nie przeszła walidacji. */
    public function renameInline(int $id, string $name): bool
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $bot = Bot::findOrFail($id);
        $name = Str::squish($name);
        $validator = \Illuminate\Support\Facades\Validator::make(['name' => $name], ['name' => BotNames::rules($bot->id)], [], ['name' => __('Bot name')]);

        if ($validator->fails()) {
            $this->dispatch('ui-toast', text: $validator->errors()->first('name'), variant: 'warning');
            unset($this->bots);

            return false;
        }

        $this->rename($bot, $name);

        return true;
    }

    /** Przywraca domyślną nazwę z BotNames, o ile nie zajął jej inny bot. */
    public function resetName(int $id): void
    {
        $this->authorizeAbility(Permission::SeasonEdit);

        $bot = Bot::findOrFail($id);
        $default = $bot->defaultName();

        if ($default === null || $default === $bot->name) {
            return;
        }

        if (Bot::where('name', $default)->where('id', '!=', $bot->id)->exists()) {
            $this->dispatch('ui-toast', text: __('The default name is used by another bot.'), variant: 'warning');

            return;
        }

        $this->rename($bot, $default);

        $this->dispatch('ui-toast', text: __('Default name restored.'), variant: 'success');
    }

    /** Wywoływana także przez @close modala, więc jest publiczna. */
    public function resetForm(): void
    {
        $this->reset('botId', 'botSlot', 'name');
        $this->resetValidation();
    }

    /* ==================================================================
     | POMOCNICZE
     * ================================================================*/

    private function rename(Bot $bot, string $newName): void
    {
        $old = $bot->name;

        if ($old === $newName) {
            return;
        }

        $bot->update(['name' => $newName]);

        Audit::log('bot.renamed', null, ['name' => $old], ['name' => $newName], __('Bot') . ' #' . $bot->sort_order);

        unset($this->bots, $this->stats);
    }

    /** Akcje Livewire to osobne żądania, więc uprawnienie sprawdzamy w każdej z nich. */
    private function authorizeAbility(Permission $permission): void
    {
        abort_unless(auth()->user()?->can($permission->value), 403);
    }
};
?>

<div class="flex h-full w-full flex-1 flex-col gap-6">

    <x-admin-hero :title="__('Bots')" icon="cpu-chip" :subtitle="__('Bots fill the empty places on the team list. Here you can change their names.')">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <x-admin-hero-stat :label="__('Bots in the database')" :value="$this->stats['total'] . ' / ' . BotNames::COUNT"
                :percent="$this->stats['total'] * 100 / BotNames::COUNT" />
            <x-admin-hero-stat :label="__('On the current list')" :value="$this->stats['onList']" />
            <x-admin-hero-stat :label="__('Renamed bots')" :value="$this->stats['renamed']" />
            <x-admin-hero-stat :label="__('Resting')" :value="$this->stats['resting']" />
        </div>
    </x-admin-hero>

    @if ($this->stats['total'] < BotNames::COUNT)
        <x-ui.callout variant="warning" icon="exclamation-triangle">{{ __('Some bots are missing. Run: php artisan db:seed --class=BotsSeeder') }}</x-ui.callout>
    @endif

    {{-- Wyszukiwarka i filtr --}}
    <div class="flex flex-col gap-3 rounded-2xl border border-ui-line bg-ui-surface p-3 sm:flex-row sm:items-center sm:p-4">
        <div class="w-full sm:w-72">
            <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search by name...')" clearable />
        </div>
        <x-ui.filter-pills model="filter" :value="$filter" :counts="['' => $this->stats['total'], 'renamed' => $this->stats['renamed'], 'resting' => $this->stats['resting']]"
            :options="['' => __('All'), 'renamed' => __('Renamed'), 'resting' => __('Resting')]" />
    </div>

    {{-- Tabela --}}
    <x-ui.table :paginate="$this->bots">
        <x-ui.table.columns>
            @foreach (['slot' => ['#', 'start'], 'name' => [__('Bot name'), 'start'], 'position' => [__('Place on the list'), 'start'], 'fame' => [__('Hall of Fame'), 'end'], 'status' => [__('Status'), 'start']] as $key => [$label, $align])
                <x-ui.table.column :align="$align" sortable :sorted="$sort === $key" :direction="$dir" wire:click="sortBy('{{ $key }}')">{{ $label }}</x-ui.table.column>
            @endforeach
            <x-ui.table.column />
        </x-ui.table.columns>

        <x-ui.table.rows>
            @forelse ($this->bots as $bot)
                <x-ui.table.row :key="'bot-'.$bot->id">
                    <x-ui.table.cell>
                        <span class="grid h-7 min-w-9 place-items-center rounded-lg bg-ui-raised px-1 text-xs font-bold tabular-nums text-ui-muted">{{ $bot->sort_order }}</span>
                    </x-ui.table.cell>
                    <x-ui.table.cell>
                        <div class="flex items-center gap-2">
                        <x-crest :team="$bot" :size="28" />
                        <div class="min-w-0 flex-1">
                        @can(\App\Enums\Permission::SeasonEdit->value)
                            {{-- Nazwa do poprawienia w miejscu: zapis po wyjściu z pola (Enter też), krótkie „Zapisano” --}}
                            <div class="flex items-center gap-2" x-data="{ saved: false, save(el) {
                                    $wire.renameInline({{ $bot->id }}, el.value).then((ok) => { if (ok) { this.saved = true; setTimeout(() => this.saved = false, 1800); } });
                                } }">
                                <input type="text" value="{{ $bot->name }}" maxlength="40" aria-label="{{ __('Bot name') }}"
                                    x-on:change="save($el)" x-on:keydown.enter.prevent="$el.blur()"
                                    class="min-h-9 w-full min-w-40 rounded-lg border border-transparent bg-transparent px-2 text-sm font-medium hover:border-ui-line focus:border-club focus:bg-ui-surface focus:outline-none">
                                <x-ui.icon x-show="saved" x-cloak name="check-circle" variant="mini" class="size-5 shrink-0 text-green-600" />
                                <a href="{{ route('bot.show', $bot) }}" wire:navigate class="shrink-0 text-ui-muted hover:text-club" title="{{ __('Bot profile') }}">
                                    <x-ui.icon name="link" variant="micro" />
                                </a>
                            </div>
                        @else
                            <x-ui.link :href="route('bot.show', $bot)" wire:navigate>{{ $bot->name }}</x-ui.link>
                        @endcan
                        </div>
                        </div>
                    </x-ui.table.cell>
                    <x-ui.table.cell>
                        @if ($bot->list_position)
                            <div class="flex items-center gap-2 whitespace-nowrap">
                                <span class="font-bold tabular-nums">{{ $bot->list_position }}.</span>
                                <span class="rounded-full bg-ui-raised px-2 py-0.5 text-[11px] font-semibold text-ui-muted">{{ \App\Enums\League::forPosition((int) $bot->list_position)->label() }}</span>
                            </div>
                        @else
                            <span class="text-ui-muted">—</span>
                        @endif
                    </x-ui.table.cell>
                    <x-ui.table.cell align="end">
                        @if ((float) $bot->fame_points > 0)
                            <span class="inline-flex items-center gap-1 font-bold tabular-nums">
                                <x-ui.icon name="trophy" variant="micro" class="text-amber-500" />{{ round((float) $bot->fame_points, 1) }}
                            </span>
                        @else
                            <span class="text-ui-muted">—</span>
                        @endif
                    </x-ui.table.cell>
                    <x-ui.table.cell>
                        <div class="flex flex-wrap items-center gap-1">
                            @if ($bot->is_active)
                                <x-ui.badge size="sm" color="green">{{ __('Playing') }}</x-ui.badge>
                            @else
                                <x-ui.badge size="sm" color="red" :title="__('Beyond place 512 of the list: rests this season, can replace a banned player')">
                                    {{ $bot->waiting_since ? __('Resting since :date', ['date' => $bot->waiting_since->translatedFormat('j M Y')]) : __('Resting') }}
                                </x-ui.badge>
                            @endif
                            @if ($bot->isRenamed())
                                <x-ui.badge size="sm" color="amber">{{ __('Renamed') }}</x-ui.badge>
                            @endif
                        </div>
                    </x-ui.table.cell>
                    <x-ui.table.cell align="end">
                        @can(\App\Enums\Permission::SeasonEdit->value)
                            <div class="flex items-center justify-end gap-1">
                                @if ($bot->isRenamed())
                                    <x-ui.btn variant="ghost" size="sm" icon="arrow-uturn-left" inset="top bottom"
                                        wire:click="resetName({{ $bot->id }})" wire:confirm="{{ __('Restore the default name of this bot?') }}" :aria-label="__('Restore default name')" />
                                @endif
                                <x-ui.btn variant="ghost" size="sm" icon="pencil-square" inset="top bottom"
                                    wire:click="edit({{ $bot->id }})" :aria-label="__('Edit')" />
                            </div>
                        @endcan
                    </x-ui.table.cell>
                </x-ui.table.row>
            @empty
                <x-ui.table.row>
                    <x-ui.table.cell colspan="6" class="py-10 text-center text-ui-muted">
                        {{ __('No bots match your search.') }}
                    </x-ui.table.cell>
                </x-ui.table.row>
            @endforelse
        </x-ui.table.rows>
    </x-ui.table>

    {{-- Modal: zmiana nazwy bota --}}
    <x-ui.modal name="bot-form" class="w-full md:w-[28rem]" @close="$wire.resetForm()">
        <form wire:submit="save" class="space-y-6">
            <div>
                <x-ui.heading size="lg">{{ __('Edit bot name') }}</x-ui.heading>
                <x-ui.text class="mt-1">{{ __('Bot') }} #{{ $botSlot }}</x-ui.text>
            </div>

            <x-ui.input wire:model="name" :label="__('Bot name')" maxlength="40" />

            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost" type="button">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="primary" type="submit">
                    <span wire:loading.remove wire:target="save">{{ __('Save changes') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                </x-ui.btn>
            </div>
        </form>
    </x-ui.modal>
</div>