<?php

use App\Models\Season;
use App\Support\SeasonChecklist;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * "Konieczne do zrobienia": wszystkie ustawienia potrzebne, żeby sezon działał poprawnie.
 * Tylko podgląd (uprawnienie season-list), każdy punkt ma przycisk do właściwej strony.
 */
new class extends Component {
    #[Url(as: 'season', except: 0)]
    public int $seasonId = 0;

    public function mount(): void
    {
        if (!Season::whereKey($this->seasonId)->exists()) {
            $this->seasonId = Season::current()?->id ?? (int) Season::orderByDesc('number')->value('id');
        }
    }

    public function render(): View
    {
        return $this->view()->title(__('To do'));
    }

    #[Computed]
    public function seasons()
    {
        return Season::orderByDesc('number')->get();
    }

    #[Computed]
    public function season(): ?Season
    {
        return Season::find($this->seasonId);
    }

    /** Punkty listy pogrupowane (Ogólne, Sezon, Lista zespołów, Uruchomienie). */
    #[Computed]
    public function groups(): array
    {
        return collect(SeasonChecklist::for($this->season))
            ->groupBy('group')
            ->all();
    }

    /** @return array{done: int, total: int} */
    #[Computed]
    public function progress(): array
    {
        $items = collect(SeasonChecklist::for($this->season));

        return ['done' => $items->where('ok', true)->count(), 'total' => $items->count()];
    }

    /** Odświeża listę po powrocie z innej strony (przycisk "Sprawdź ponownie"). */
    public function recheck(): void
    {
        unset($this->groups, $this->progress, $this->season);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">

    {{-- Baner (2.12.2026): postęp przygotowania sezonu, wybór sezonu i ponowne sprawdzenie --}}
    @php
        $progress = $this->progress;
        $percent = $progress['total'] > 0 ? round(($progress['done'] / $progress['total']) * 100) : 0;
    @endphp
    <x-admin-hero :title="__('To do')" icon="check-circle" :subtitle="__('Everything that must be set up for the season to work correctly.')"
        :eyebrow="$this->season ? $this->season->title . ' · ' . $this->season->status->label() : null">
        <div class="grid grid-cols-2 gap-3 sm:max-w-lg">
            <x-admin-hero-stat :label="__(':done of :total done', ['done' => $progress['done'], 'total' => $progress['total']])" :value="$percent . '%'" :percent="$percent"
                :tone="$progress['done'] === $progress['total'] ? 'good' : null" />
            <x-admin-hero-stat :label="__('Left to do')" :value="$progress['total'] - $progress['done']" :tone="$progress['done'] < $progress['total'] ? 'warn' : 'good'" />
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button type="button" wire:click="recheck" class="inline-flex items-center gap-1.5 rounded-xl bg-(--club-accent) px-3 py-2 text-sm font-bold text-(--club-deep) transition hover:brightness-105"><x-ui.icon name="arrow-path" variant="mini" class="size-4" />{{ __('Check again') }}</button>
        </div>
    </x-admin-hero>

    @if ($this->seasons->count() > 1)
        <div class="w-full sm:w-64">
            <x-ui.select wire:model.live="seasonId" :label="__('Season')">
                @foreach ($this->seasons as $option)
                    <x-ui.select.option :value="$option->id">{{ $option->title }} ({{ $option->status->label() }})</x-ui.select.option>
                @endforeach
            </x-ui.select>
        </div>
    @endif

    @foreach ($this->groups as $group => $items)
        <x-ui.card class="space-y-1">
            <x-ui.heading class="mb-2">{{ $group }}</x-ui.heading>

            <ul class="divide-y divide-ui-line">
                @foreach ($items as $item)
                    <li class="flex items-center gap-3 py-3"
                        wire:key="check-{{ $loop->parent->index }}-{{ $loop->index }}">
                        @if ($item['ok'])
                            <x-ui.icon name="check-circle" class="size-6 shrink-0 text-green-500" />
                        @else
                            <x-ui.icon name="exclamation-circle" class="size-6 shrink-0 text-amber-500" />
                        @endif

                        <div class="min-w-0 flex-1">
                            <div>{{ $item['title'] }}</div>
                            @if (!$item['ok'] && $item['hint'])
                                <code class="text-xs text-ui-muted">{{ $item['hint'] }}</code>
                            @endif
                        </div>

                        @if ($item['detail'] !== '')
                            <span class="shrink-0 text-sm tabular-nums text-ui-muted">{{ $item['detail'] }}</span>
                        @endif

                        @if (!$item['ok'] && $item['route'] && \Illuminate\Support\Facades\Route::has($item['route']))
                            <x-ui.btn size="sm"
                                :href="route($item['route'], $this->seasonId ? ['season' => $this->seasonId] : [])"
                                wire:navigate>
                                {{ __('Fix') }}
                            </x-ui.btn>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    @endforeach
</div>
