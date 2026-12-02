<?php

use App\Enums\Permission;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Support\Audit;
use App\Support\EuropeanQualification;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Kwalifikacje do pucharów europejskich: kolejność kryteriów (tytuły poprzedniego sezonu) ustawiana strzałkami
 * i podgląd listy kwalifikacji dla wybranego sezonu (kto zagra w LM, LE i LK). Po kryteriach zawsze idą tabele lig
 * (od Ekstraklasy, według miejsca) i Liga podwórkowa, a ludzie są przed botami (EuropeanQualification).
 * Podgląd: season-list, zmiany: season-edit.
 * Nowy wygląd (2.12.2026): baner z liczbami (ludzie i boty w pucharach, miejsca z tytułów), podgląd w zakładkach
 * pucharów z wyszukiwarką zespołu i rozkładem powodów kwalifikacji.
 */
new class extends Component {
    #[Url(as: 'season', except: 0)]
    public int $seasonId = 0;

    /** @var list<string> */
    public array $criteria = [];

    public function mount(): void
    {
        $this->criteria = EuropeanQualification::order();

        if (!Season::whereKey($this->seasonId)->exists()) {
            $this->seasonId = (int) Season::orderByDesc('number')->value('id');
        }
    }

    public function render(): View
    {
        return $this->view()->title(__('European qualification'));
    }

    #[Computed]
    public function seasons()
    {
        return Season::orderByDesc('number')->get();
    }

    /**
     * Podgląd: 72 pierwsze zespoły listy kwalifikacji z pucharem, rozstawieniem i powodem.
     *
     * @return list<array{cup: int, seed: int, team: ?SeasonTeam, reason: string, title: bool}>
     */
    #[Computed]
    public function preview(): array
    {
        $season = Season::find($this->seasonId);

        if (!$season) {
            return [];
        }

        $ranking = array_slice(EuropeanQualification::ranking($season), 0, EuropeanQualification::PER_CUP * 3);
        $teams = SeasonTeam::with(['user', 'bot'])->whereIn('id', array_column($ranking, 'team'))->get()->keyBy('id');
        $labels = EuropeanQualification::labels() + ['fill' => __('League table'), 'list' => __('Season list')];

        $rows = [];
        foreach ($ranking as $index => $row) {
            $rows[] = [
                'cup' => intdiv($index, EuropeanQualification::PER_CUP),
                'seed' => $index % EuropeanQualification::PER_CUP + 1,
                'team' => $teams->get($row['team']),
                'reason' => $labels[$row['reason']] ?? $row['reason'],
                // Miejsce z tytułu poprzedniego sezonu (kryterium), a nie z tabeli albo listy.
                'title' => !in_array($row['reason'], ['fill', 'list'], true),
            ];
        }

        return $rows;
    }

    public function move(int $index, int $step): void
    {
        $this->authorizeEdit();
        $target = $index + $step;

        if (!isset($this->criteria[$index], $this->criteria[$target])) {
            return;
        }

        [$this->criteria[$index], $this->criteria[$target]] = [$this->criteria[$target], $this->criteria[$index]];
        $this->persist();
    }

    public function resetOrder(): void
    {
        $this->authorizeEdit();
        EuropeanQualification::resetOrder();
        $this->criteria = EuropeanQualification::order();
        Audit::log('european_qualification.reset', null, [], ['order' => implode(', ', $this->criteria)], __('European qualification'));
        unset($this->preview);
    }

    private function persist(): void
    {
        $before = EuropeanQualification::order();
        EuropeanQualification::saveOrder($this->criteria);
        Audit::log('european_qualification.updated', null, ['order' => implode(', ', $before)], ['order' => implode(', ', $this->criteria)], __('European qualification'));
        unset($this->preview);
    }

    private function authorizeEdit(): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    @php
        $preview = collect($this->preview);
        $cups = [
            ['name' => __('Champions League'), 'icon' => 'star', 'tone' => 'bg-(--club-deep) text-white', 'dot' => 'bg-(--club-accent)'],
            ['name' => __('Europa League'), 'icon' => 'trophy', 'tone' => 'bg-orange-600 text-white', 'dot' => 'bg-orange-300'],
            ['name' => __('Conference League'), 'icon' => 'sparkles', 'tone' => 'bg-emerald-700 text-white', 'dot' => 'bg-emerald-300'],
        ];
        $bots = $preview->filter(fn ($row) => $row['team']?->is_bot)->count();
    @endphp

    <x-admin-hero :title="__('European qualification')" icon="globe-europe-africa"
        :subtitle="__('The first 24 teams of the qualification list play in the Champions League, the next 24 in the Europa League and the next 24 in the Conference League. Each team counts once, at its highest title. Human teams come first, bots only fill the free places.')">
        @if ($preview->isNotEmpty())
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <x-admin-hero-stat :label="__('Places in the cups')" :value="$preview->count() . ' / ' . \App\Support\EuropeanQualification::PER_CUP * 3"
                    :percent="$preview->count() * 100 / (\App\Support\EuropeanQualification::PER_CUP * 3)" />
                <x-admin-hero-stat :label="__('Human teams')" :value="$preview->count() - $bots" tone="good" />
                <x-admin-hero-stat :label="__('Bots')" :value="$bots" :tone="$bots > 0 ? 'warn' : null" />
                <x-admin-hero-stat :label="__('Places from titles')" :value="$preview->where('title', true)->count()" />
            </div>
        @endif
    </x-admin-hero>

    <div class="grid gap-6 xl:grid-cols-[24rem_1fr]">
        <x-ui.card class="space-y-3 self-start xl:sticky xl:top-4">
            <div class="flex items-center justify-between gap-2">
                <x-ui.heading>{{ __('Order of the criteria') }}</x-ui.heading>
                @can(\App\Enums\Permission::SeasonEdit->value)
                    <x-ui.btn size="xs" variant="ghost" icon="arrow-path" wire:click="resetOrder">{{ __('Default order') }}</x-ui.btn>
                @endcan
            </div>
            <ol class="space-y-1.5">
                @foreach ($criteria as $index => $key)
                    @php($used = $preview->where('reason', \App\Support\EuropeanQualification::labels()[$key] ?? $key)->count())
                    <li class="flex items-center gap-2 rounded-xl border border-ui-line bg-ui-surface px-2 py-1.5 text-sm transition hover:border-club/40" wire:key="criterion-{{ $key }}">
                        <span class="{{ $index < 3 ? 'bg-(--club-accent) text-(--club-deep)' : 'bg-ui-raised text-ui-muted' }} grid size-7 shrink-0 place-items-center rounded-lg text-xs font-bold tabular-nums">{{ $index + 1 }}</span>
                        <span class="min-w-0 flex-1 leading-tight">{{ \App\Support\EuropeanQualification::labels()[$key] ?? $key }}</span>
                        @if ($used > 0)
                            <span class="shrink-0 rounded-md bg-club/10 px-1.5 py-0.5 text-[11px] font-bold text-club tabular-nums" title="{{ __('Teams qualified by this criterion') }}">{{ $used }}</span>
                        @endif
                        @can(\App\Enums\Permission::SeasonEdit->value)
                            <x-ui.btn size="xs" variant="ghost" icon="chevron-up" wire:click="move({{ $index }}, -1)" :disabled="$index === 0" :aria-label="__('Up')" />
                            <x-ui.btn size="xs" variant="ghost" icon="chevron-down" wire:click="move({{ $index }}, 1)" :disabled="$index === count($criteria) - 1" :aria-label="__('Down')" />
                        @endcan
                    </li>
                @endforeach
                <li class="flex items-center gap-2 rounded-xl border border-dashed border-ui-line px-2 py-1.5 text-sm text-ui-muted">
                    <span class="grid size-7 shrink-0 place-items-center text-xs tabular-nums">{{ count($criteria) + 1 }}</span>
                    <span>{{ __('The rest by league level and table place (Ekstraklasa 2-10, I liga … C klasa, then Liga podwórkowa)') }}</span>
                </li>
            </ol>
            <x-ui.text class="text-xs">{{ __('In season 1 (no previous season) the teams go in the order of the season list.') }}</x-ui.text>
        </x-ui.card>

        {{-- Podgląd: zakładki pucharów, wyszukiwarka zespołu (po stronie przeglądarki) i rozkład powodów --}}
        <div class="space-y-4" x-data="{ cup: 0, q: '' }">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <x-ui.heading size="lg">{{ __('Preview') }}</x-ui.heading>
                    <x-ui.text class="text-xs">{{ __('The cups are created with these teams when the season is approved. Changing the order later does not change existing cups.') }}</x-ui.text>
                </div>
                @if ($this->seasons->count() > 1)
                    <div class="w-full sm:w-56">
                        <x-ui.select wire:model.live="seasonId" :label="__('Season')">
                            @foreach ($this->seasons as $option)
                                <x-ui.select.option :value="$option->id">{{ $option->title }} ({{ $option->status->label() }})</x-ui.select.option>
                            @endforeach
                        </x-ui.select>
                    </div>
                @endif
            </div>

            @if ($preview->isEmpty())
                <x-ui.card><x-ui.text>{{ __('The season has no team list yet.') }}</x-ui.text></x-ui.card>
            @else
                <div class="grid grid-cols-3 gap-2" role="tablist">
                    @foreach ($cups as $c => $cupInfo)
                        @php($inCup = $preview->where('cup', $c))
                        <button type="button" role="tab" x-on:click="cup = {{ $c }}" :aria-selected="cup === {{ $c }}"
                            class="{{ $cupInfo['tone'] }} relative overflow-hidden rounded-2xl p-3 text-start transition"
                            :class="cup === {{ $c }} ? 'ring-2 ring-offset-2 ring-(--club-accent) ring-offset-ui-bg' : 'opacity-60 hover:opacity-90'">
                            <span class="ui-stripes pointer-events-none absolute inset-0"></span>
                            <span class="relative flex items-center gap-2">
                                <x-ui.icon :name="$cupInfo['icon']" variant="mini" class="size-5 shrink-0" />
                                <span class="truncate text-xs font-bold sm:text-sm">{{ $cupInfo['name'] }}</span>
                            </span>
                            <span class="relative mt-1 block font-display text-2xl font-bold tabular-nums">{{ $inCup->count() }}</span>
                            <span class="relative block text-[11px] opacity-80">{{ trans_choice(':count bot|:count bots', $inCup->filter(fn ($row) => $row['team']?->is_bot)->count()) }}</span>
                        </button>
                    @endforeach
                </div>

                <div class="w-full sm:w-72">
                    <x-ui.input x-model="q" icon="magnifying-glass" :placeholder="__('Find a team...')" :aria-label="__('Find a team')" />
                </div>

                @foreach ($cups as $c => $cupInfo)
                    @php($inCup = $preview->where('cup', $c))
                    <div x-show="cup === {{ $c }} || q.length > 1" x-cloak class="space-y-3" wire:key="cup-{{ $c }}">
                        {{-- Rozkład powodów kwalifikacji w pucharze --}}
                        <div x-show="q.length < 2" class="flex flex-wrap gap-1.5">
                            @foreach ($inCup->countBy('reason')->sortDesc() as $reason => $count)
                                <span class="rounded-full bg-ui-raised px-2.5 py-1 text-xs"><b class="tabular-nums">{{ $count }}</b> · {{ $reason }}</span>
                            @endforeach
                        </div>
                        <div class="grid gap-2 sm:grid-cols-2 2xl:grid-cols-3">
                            @foreach ($inCup as $row)
                                <div x-show="q.length < 2 || @js(mb_strtolower((string) $row['team']?->name)).includes(q.toLowerCase())"
                                    class="flex items-center gap-3 rounded-xl border border-ui-line bg-ui-surface px-3 py-2.5" wire:key="q-{{ $c }}-{{ $row['seed'] }}">
                                    <span class="{{ $cupInfo['tone'] }} grid size-9 shrink-0 place-items-center rounded-lg font-display text-sm font-bold tabular-nums">{{ $row['seed'] }}</span>
                                    <div class="min-w-0 flex-1">
                                        <div class="flex items-center gap-1.5">
                                            <span class="truncate text-sm {{ $row['team']?->is_bot ? 'text-ui-muted' : 'font-semibold' }}">{{ $row['team']?->name ?? '—' }}</span>
                                            @if ($row['team']?->is_bot)
                                                <x-ui.badge size="sm" color="zinc">{{ __('Bot') }}</x-ui.badge>
                                            @endif
                                        </div>
                                        <div class="flex items-center gap-1 truncate text-xs {{ $row['title'] ? 'font-semibold text-amber-700 dark:text-amber-400' : 'text-ui-muted' }}">
                                            @if ($row['title'])<x-ui.icon name="trophy" variant="micro" class="shrink-0" />@endif
                                            <span class="truncate">{{ $row['reason'] }}</span>
                                            <span x-show="q.length > 1" class="text-ui-muted">· {{ $cupInfo['name'] }}</span>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            @endif
        </div>
    </div>
</div>
