<?php

use App\Enums\Permission;
use App\Support\Audit;
use App\Support\Crests;
use App\Support\Modules;
use App\Support\PageCache;
use App\Support\Pennant;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/** Moduły gry (App\Support\Modules): przełączniki włączające i wyłączające całe funkcje, np. sparingi. */
new class extends Component {
    /** @var array<string, bool> */
    public array $enabled = [];

    /** Niebieski proporzec (27.12.2026): ile barw ma fana (1–4) i same barwy. */
    public int $pennantCount = 2;

    /** @var list<string> */
    public array $pennantColors = [];

    /** @var array<string, int> wagi losowania meczu o proporzec: league, cup, european, legends */
    public array $pennantWeights = [];

    public function mount(): void
    {
        $this->enabled = Modules::all();
        $colors = Pennant::colors();
        $this->pennantCount = count($colors);
        $this->pennantColors = array_values(array_replace(['#0b4ea2', '#ffffff', '#0b2f74', '#f0c45a'], $colors));
        $this->pennantWeights = Pennant::weights();
    }

    public function savePennantWeights(): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);
        $this->validate(['pennantWeights.*' => ['required', 'integer', 'between:0,5']]);

        $before = Pennant::weights();
        Pennant::saveWeights(array_map('intval', $this->pennantWeights));
        $this->pennantWeights = Pennant::weights();
        Audit::log('pennant.weights', null, ['weights' => $before], ['weights' => $this->pennantWeights], __('Blue pennant'));
        $this->dispatch('ui-toast', variant: 'success', text: __('Settings saved.'));
    }

    /** Szkic artykułu zapowiadającego Niebieski proporzec (27.12.2026, App\Support\PennantArticle) i przejście do szkiców. */
    public function createPennantArticle(): void
    {
        abort_unless(auth()->user()?->can(Permission::NewsCreate->value), 403);
        $news = \App\Support\PennantArticle::draft();
        Audit::log('news.created', null, [], $news->only(['title', 'published_at']), $news->title);
        $this->redirectRoute('dashboard.news', ['status' => 'draft'], navigate: true);
    }

    public function savePennantColors(): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);
        $this->validate([
            'pennantCount' => ['required', 'integer', 'between:1,4'],
            'pennantColors.*' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $before = Pennant::colors();
        Pennant::saveColors(array_slice($this->pennantColors, 0, $this->pennantCount));
        Audit::log('pennant.colors', null, ['colors' => $before], ['colors' => Pennant::colors()], __('Blue pennant'));
        $this->dispatch('ui-toast', variant: 'success', text: __('Settings saved.'));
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
        if ($module === Modules::PENNANT) {
            Pennant::forget(); // oznaczenia od razu, historia policzy się przy pierwszym odczycie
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

    {{-- Barwy fany Niebieskiego proporca (27.12.2026): 1. i 2. krata, 3. pasy u góry i u dołu, 4. obwódka --}}
    @if ($enabled[\App\Support\Modules::PENNANT] ?? false)
        <x-ui.card class="max-w-2xl space-y-4">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h3 class="font-semibold">{{ __('Blue pennant colours') }}</h3>
                    <p class="text-sm text-ui-muted">{{ __('1st and 2nd colour: the checks (with one colour the second is its lighter shade), 3rd: stripes along the top and bottom edge, 4th: the edging.') }}</p>
                </div>
                <span class="w-20 shrink-0 pt-2">{!! \App\Support\Pennant::flag() !!}</span>
            </div>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-5">
                <label class="flex flex-col gap-1 text-sm">
                    <span class="text-ui-muted">{{ __('Number of colours') }}</span>
                    <select wire:model.live="pennantCount" class="h-10 rounded-lg border border-ui-line bg-ui-surface px-2" @disabled(! $canEdit)>
                        @foreach ([1, 2, 3, 4] as $n)
                            <option value="{{ $n }}">{{ $n }}</option>
                        @endforeach
                    </select>
                </label>
                @foreach ([0, 1, 2, 3] as $i)
                    @if ($i < $pennantCount)
                        <label class="flex flex-col gap-1 text-sm" wire:key="pennant-color-{{ $i }}">
                            <span class="text-ui-muted">{{ __('Colour :number', ['number' => $i + 1]) }}</span>
                            <input type="color" wire:model="pennantColors.{{ $i }}" class="h-10 w-full cursor-pointer rounded-lg border border-ui-line bg-ui-surface" @disabled(! $canEdit)>
                        </label>
                    @endif
                @endforeach
            </div>
            @if ($canEdit)
                <x-ui.button wire:click="savePennantColors" variant="primary">{{ __('Save') }}</x-ui.button>
            @endif
        </x-ui.card>

        {{-- Wagi losowania meczu o proporzec (27.12.2026): większa waga = częściej, 0 = tylko gdy nie ma innych meczów --}}
        <x-ui.card class="max-w-2xl space-y-4">
            <div>
                <h3 class="font-semibold">{{ __('Blue pennant: match draw') }}</h3>
                <p class="text-sm text-ui-muted">{{ __('Every matchday one match of the holder against a human is drawn. A higher weight makes a competition come up more often (2 = twice as often as 1), 0 = only when there is no other match. A new setting changes only the draw of the next matchday.') }}</p>
            </div>
            @php
                $weightLabels = ['league' => __('League'), 'cup' => __('Polish Cup'), 'european' => __('European cups'), 'legends' => \App\Enums\CompetitionType::Legends->label()];
                $weightTotal = max(1, array_sum(array_map('intval', $pennantWeights)));
            @endphp
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach ($weightLabels as $key => $weightLabel)
                    <label class="flex flex-col gap-1 text-sm" wire:key="pennant-weight-{{ $key }}">
                        <span class="text-ui-muted">{{ $weightLabel }}</span>
                        <select wire:model.live="pennantWeights.{{ $key }}" class="h-10 rounded-lg border border-ui-line bg-ui-surface px-2" @disabled(! $canEdit)>
                            @foreach ([0, 1, 2, 3, 4, 5] as $w)
                                <option value="{{ $w }}">× {{ $w }}</option>
                            @endforeach
                        </select>
                    </label>
                @endforeach
            </div>
            <p class="text-xs text-ui-muted">{{ __('Example: a holder with one match in every competition has these chances: :chances.', ['chances' => collect($weightLabels)->map(fn ($l, $k) => $l . ' ' . round(100 * (int) ($pennantWeights[$k] ?? 0) / $weightTotal) . '%')->implode(', ')]) }}</p>
            @if ($canEdit)
                <x-ui.button wire:click="savePennantWeights" variant="primary">{{ __('Save') }}</x-ui.button>
            @endif
        </x-ui.card>

        {{-- Artykuł zapowiadający zabawę (27.12.2026): szkic w Aktualnościach do poprawienia i publikacji --}}
        @if (auth()->user()?->can(Permission::NewsCreate->value))
            <x-ui.card class="max-w-2xl space-y-3">
                <div>
                    <h3 class="font-semibold">{{ __('Blue pennant: announcement article') }}</h3>
                    <p class="text-sm text-ui-muted">{{ __('A ready article that explains the rules, how to spot the holder, both trophies and where to follow the pennant. It lands in News as a draft with a cover, so you can edit it before publishing.') }}</p>
                </div>
                <x-ui.button wire:click="createPennantArticle" wire:loading.attr="disabled" icon="newspaper">{{ __('Create a news draft') }}</x-ui.button>
            </x-ui.card>
        @endif
    @endif
</div>
