<?php

use App\Actions\Competitions\DrawSwissRound;
use App\Enums\MatchdayStatus;
use App\Enums\Permission;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\Season;
use App\Support\AdminAlerts;
use App\Support\Audit;
use App\Support\Standings;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Strona główna panelu (nowy pulpit, 2.12.2026): karta „Dziś” z krokami dnia meczowego najbliższej kolejki,
 * tydzień do tygodnia z ostatnich 4 tygodni (App\Support\AdminPulse), typy na żywo (osobny komponent, co 20 s),
 * „Do zrobienia” (czego brakuje, żeby rozgrywki działały, App\Support\AdminAlerts) z szybkimi akcjami
 * i postęp sezonu.
 */
new class extends Component {
    public function render(): View
    {
        return $this->view()->title(__('Dashboard'));
    }

    #[Computed]
    public function alerts(): array
    {
        return AdminAlerts::all();
    }

    #[Computed]
    public function season(): ?Season
    {
        return Season::current();
    }

    /** Następny krok: pierwsze pilne powiadomienie albo ostrzeżenie (lista jest posortowana od najpilniejszych). */
    #[Computed]
    public function nextStep(): ?array
    {
        return collect($this->alerts)->first(fn($a) => $a['level'] !== AdminAlerts::INFO);
    }

    /**
     * Pasek postępu sezonu (trwającego albo najbliższego, a gdy ich nie ma, ostatniego):
     * utworzenie, rozgrywki, mecze kolejek, start, rozegrane kolejki, koniec.
     *
     * @return array{season: ?Season, steps: array<int, array{label: string, done: bool, detail: ?string}>}
     */
    #[Computed]
    public function seasonProgress(): array
    {
        $season = $this->season
            ?? Season::whereIn('status', [SeasonStatus::Draft->value, SeasonStatus::Approved->value])->orderBy('number')->first()
            ?? Season::orderByDesc('number')->first();

        if (!$season) {
            return ['season' => null, 'steps' => []];
        }

        $matchdays = Matchday::where('season_id', $season->id)->get();
        $filled = $matchdays->filter(fn(Matchday $m) => $m->isFilled())->count();
        $played = $matchdays->where('status', MatchdayStatus::Played)->count();
        $status = $season->status;
        $after = fn(SeasonStatus ...$statuses) => in_array($status, $statuses, true);

        return [
            'season' => $season,
            'steps' => [
                ['label' => __('Season created'), 'done' => true, 'detail' => null],
                ['label' => __('Competitions'), 'done' => $after(SeasonStatus::Approved, SeasonStatus::Active, SeasonStatus::Finished), 'detail' => null],
                ['label' => __('Lech matches'), 'done' => $filled >= Matchday::PER_SEASON || $after(SeasonStatus::Finished), 'detail' => $filled . ' / ' . Matchday::PER_SEASON],
                ['label' => __('Season started'), 'done' => $after(SeasonStatus::Active, SeasonStatus::Finished), 'detail' => null],
                ['label' => __('Matchdays played'), 'done' => $played >= Matchday::PER_SEASON || $after(SeasonStatus::Finished), 'detail' => $played . ' / ' . Matchday::PER_SEASON],
                ['label' => __('Season finished'), 'done' => $after(SeasonStatus::Finished), 'detail' => null],
            ],
        ];
    }

    /** Najbliższa kolejka bez wyniku. */
    #[Computed]
    public function nextMatchday(): ?Matchday
    {
        return $this->season
            ? Matchday::where('season_id', $this->season->id)->where('status', '!=', MatchdayStatus::Played->value)->orderBy('number')->first()
            : null;
    }

    /**
     * Kroki dnia meczowego najbliższej kolejki (mecz, pytania, publikacja, typowanie, skład, wynik, rozliczenie).
     *
     * @return list<array{key: string, label: string, note: string, state: string, route: string, params: array<string, int|string>}>
     */
    #[Computed]
    public function steps(): array
    {
        return $this->nextMatchday ? \App\Support\AdminPulse::steps($this->nextMatchday) : [];
    }

    /**
     * Tydzień do tygodnia: etykieta, wartości 4 tygodni (od najstarszego), zmiana do poprzedniego tygodnia.
     *
     * @return list<array{label: string, values: list<int>, change: ?int, diff: int}>
     */
    #[Computed]
    public function kpis(): array
    {
        $weeks = \App\Support\AdminPulse::weeks();
        $labels = ['players' => __('Active players'), 'tips' => __('Tips placed'), 'visits' => __('Visits'), 'accounts' => __('New accounts')];

        return array_values(array_map(fn (string $key) => [
            'label' => $labels[$key],
            'values' => $weeks[$key],
            'change' => \App\Support\AdminPulse::change($weeks[$key]),
            'diff' => (int) end($weeks[$key]) - (int) ($weeks[$key][count($weeks[$key]) - 2] ?? 0),
        ], array_keys($labels)));
    }

    /** Przerwane przeliczenie kolejki: dokończenie brakujących kroków (Support\RecalcSteps). */
    public function resumeRecalculation(int $matchdayId): void
    {
        abort_unless(auth()->user()->can(Permission::SeasonEdit->value), 403);

        $done = \App\Support\RecalcSteps::retry($matchdayId);
        unset($this->alerts, $this->nextStep);
        $this->dispatch('ui-toast', variant: $done ? 'success' : 'danger', text: $done
            ? __('The recalculation is finished.')
            : __('Not everything could be updated. Details are in the alert and in the logs.'));
    }

    /** Gracze z rolą bez miejsca na liście sezonu trafiają do Ligi podwórkowej (jak przy zmianie roli, Roster::place). */
    public function placeUnlisted(int $seasonId): void
    {
        abort_unless(auth()->user()->can(Permission::SeasonEdit->value), 403);

        $season = Season::findOrFail($seasonId);
        $placed = 0;

        foreach (\App\Support\Players::unlisted($season->id)->orderBy('created_at')->orderBy('id')->get() as $user) {
            if (DB::transaction(fn() => \App\Support\Roster::place($season->id, $user->id, \App\Enums\League::Podworkowa), \App\Support\Roster::ATTEMPTS)) {
                $placed++;
                Audit::log('season_list.player_assigned', $user, [], ['league' => \App\Enums\League::Podworkowa->label()], ($user->team_name ?: $user->name) . ' (' . $season->title . ')');
            }
        }

        unset($this->alerts, $this->nextStep);
        $this->dispatch('ui-toast', text: trans_choice(':count player added to Liga podwórkowa.|:count players added to Liga podwórkowa.', $placed, ['count' => $placed]), variant: 'success');
    }

    /** Losuje kolejną rundę Ligi podwórkowej (runda 1 z listy, dalsze z klasyfikacji). */
    public function drawSwiss(int $competitionId): void
    {
        abort_unless(auth()->user()->can(Permission::SeasonEdit->value), 403);

        $competition = Competition::findOrFail($competitionId);
        $round = (int) Fixture::where('competition_id', $competition->id)->max('round') + 1;

        try {
            $matches = app(DrawSwissRound::class)->handle($competition, $round, $round > 1 ? Standings::rankedEntryIds($competition) : null);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', text: $e->getMessage(), variant: 'danger');

            return;
        }

        unset($this->alerts, $this->nextStep, $this->seasonProgress);
        $this->dispatch('ui-toast', text: __('Round :round drawn: :matches.', ['round' => $round, 'matches' => trans_choice(':count match|:count matches', $matches)]), variant: 'success');
    }
}; ?>

{{-- Telefon (24.12.2026): po karcie „Dziś” najpierw „Do zrobienia” i typy na żywo, statystyki tygodnia i postęp sezonu niżej (order). --}}
<div class="flex h-full w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <x-ui.subheading class="first-letter:uppercase">{{ now()->translatedFormat('l, j F') }}</x-ui.subheading>
            <x-ui.heading size="xl" level="1">{{ __('Good morning, :name', ['name' => auth()->user()->name]) }}</x-ui.heading>
        </div>
        <x-ui.btn icon="globe-alt" :href="route('home')">{{ __('Public site') }}</x-ui.btn>
    </div>

    {{-- Dziś: najbliższa kolejka, odliczanie do gwizdka i kroki dnia meczowego (zielone zrobione, niebieskie teraz) --}}
    @if ($md = $this->nextMatchday)
        <x-ui.card class="space-y-4" wire:key="today">
            <div class="flex flex-wrap items-center gap-4">
                <span class="grid size-12 shrink-0 place-items-center rounded-xl bg-club font-display text-xl font-bold text-club-ink tabular-nums">{{ $md->number }}</span>
                <div class="min-w-0 flex-1">
                    <div class="text-xs font-semibold uppercase tracking-wider text-ui-muted">{{ __('Today') }} · {{ __('Matchday :number', ['number' => $md->number]) }} · {{ $this->season?->title }}</div>
                    <div class="text-lg font-bold leading-tight">{{ $md->isFilled() ? $md->fixture : __('No rival or date') }}</div>
                </div>
                @if ($md->kickoff_at && $md->kickoff_at->isFuture())
                    <div class="text-end">
                        <div class="text-xs text-ui-muted">{{ __('Kick-off in') }}</div>
                        <div class="font-display text-xl font-bold tabular-nums">{{ $md->kickoff_at->diffForHumans(now(), \Carbon\CarbonInterface::DIFF_ABSOLUTE, true, 2) }}</div>
                    </div>
                @endif
            </div>
            <ol class="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-7">
                @foreach ($this->steps as $item)
                    <li wire:key="step-{{ $item['key'] }}">
                        <a href="{{ \Illuminate\Support\Facades\Route::has($item['route']) ? route($item['route'], $item['params']) : '#' }}" wire:navigate
                            class="block h-full rounded-xl border border-ui-line p-2.5 transition hover:border-club/50">
                            <span class="{{ ['done' => 'bg-green-600', 'now' => 'bg-club', 'todo' => 'bg-ui-line'][$item['state']] }} mb-2 block h-1.5 rounded-full"></span>
                            <span class="block text-sm font-semibold">{{ $item['label'] }}</span>
                            <span class="block truncate text-xs text-ui-muted tabular-nums">{{ $item['note'] }}</span>
                        </a>
                    </li>
                @endforeach
            </ol>
            {{-- Następny krok: najpilniejsza sprawa z „Do zrobienia” z jednym przyciskiem --}}
            @if ($step = $this->nextStep)
                <div class="flex flex-wrap items-center gap-3 rounded-xl bg-club/5 p-3">
                    <x-ui.icon :name="$step['icon']" class="size-6 shrink-0 text-club" />
                    <div class="min-w-0 flex-1 text-sm"><span class="font-semibold">{{ __('Next step') }}:</span> {{ $step['title'] }}</div>
                    @if ($step['action'])
                        <x-ui.btn size="sm" variant="primary" wire:click="{{ $step['action']['method'] }}({{ $step['action']['arg'] }})">{{ $step['action']['label'] }}</x-ui.btn>
                    @endif
                    @if ($step['route'] && \Illuminate\Support\Facades\Route::has($step['route']))
                        <x-ui.btn size="sm" :variant="$step['action'] ? 'filled' : 'primary'" icon-trailing="arrow-right" :href="route($step['route'], $step['params'])" wire:navigate>{{ __('Go') }}</x-ui.btn>
                    @endif
                </div>
            @endif
        </x-ui.card>
    @endif

    {{-- Tydzień do tygodnia: wartość bieżącego tygodnia, zmiana i słupki 4 tygodni --}}
    <section class="space-y-3 max-lg:order-1">
        <div>
            <x-ui.heading size="lg">{{ __('Week to week') }}</x-ui.heading>
            <x-ui.text size="sm">{{ __('Last 4 weeks · change against the previous week') }}</x-ui.text>
        </div>
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            @foreach ($this->kpis as $kpi)
                @php
                    $up = ($kpi['change'] ?? $kpi['diff']) >= 0;
                    $peak = max(1, ...$kpi['values']);
                @endphp
                <x-ui.card class="max-sm:p-3" wire:key="kpi-{{ $loop->index }}">
                  <div class="flex items-end justify-between gap-2">
                    <div class="min-w-0">
                        <x-ui.text size="sm">{{ $kpi['label'] }}</x-ui.text>
                        <div class="font-display text-2xl font-bold tabular-nums sm:text-3xl">{{ number_format(end($kpi['values']), 0, ',', ' ') }}</div>
                        <span class="{{ $up ? 'bg-green-500/10 text-green-700 dark:text-green-400' : 'bg-red-500/10 text-red-700 dark:text-red-400' }} inline-block rounded-md px-1.5 py-0.5 text-xs font-bold tabular-nums">
                            {{ $up ? '▲' : '▼' }} {{ $kpi['change'] !== null ? abs($kpi['change']).'%' : abs($kpi['diff']) }}
                        </span>
                    </div>
                    <div class="flex h-12 shrink-0 items-end gap-1" aria-hidden="true">
                        @foreach ($kpi['values'] as $value)
                            <span class="{{ $loop->last ? 'bg-club' : 'bg-club/25' }} w-2 rounded-sm sm:w-3" style="height: {{ max(8, (int) round($value / $peak * 48)) }}px" title="{{ $value }}"></span>
                        @endforeach
                    </div>
                  </div>
                </x-ui.card>
            @endforeach
        </div>
    </section>

    <div class="grid gap-4 lg:grid-cols-3">
        {{-- Typy na żywo: osobny komponent odświeżany co 20 s --}}
        <x-ui.card class="lg:col-span-2">
            @if ($this->nextMatchday)
                <livewire:pages::dashboard.tips-live :matchday-id="$this->nextMatchday->id" :key="'tips-live-'.$this->nextMatchday->id" />
            @else
                <x-ui.heading size="lg">{{ __('Live tips') }}</x-ui.heading>
                <x-ui.text>{{ __('No matchday in progress.') }}</x-ui.text>
            @endif
        </x-ui.card>

        {{-- Do zrobienia: powiadomienia z szybkimi akcjami --}}
        <x-ui.card class="max-lg:order-first">
          {{-- Karta opakowuje treść w jeden blok, więc odstępy między powiadomieniami daje ten kontener. --}}
          <div class="space-y-2">
            <div class="flex items-center justify-between gap-2">
                <x-ui.heading size="lg">{{ __('Things to do') }}</x-ui.heading>
                <x-ui.btn size="sm" variant="ghost" icon="arrow-path" wire:click="$refresh" :aria-label="__('Check again')" />
            </div>
            @forelse ($this->alerts as $alert)
                @php($dot = ['danger' => 'bg-red-600', 'warning' => 'bg-amber-500', 'info' => 'bg-club'][$alert['level']])
                <div class="flex items-start gap-3 rounded-xl border border-ui-line p-2.5" wire:key="alert-{{ $loop->index }}">
                    <span class="{{ $dot }} mt-1.5 size-2.5 shrink-0 rounded-full"></span>
                    <div class="min-w-0 flex-1">
                        <div class="text-sm font-semibold">{{ $alert['title'] }}</div>
                        <div class="text-xs text-ui-muted">{{ $alert['detail'] }}</div>
                        @if ($alert['action'] || ($alert['route'] && \Illuminate\Support\Facades\Route::has($alert['route'])))
                            <div class="mt-2 flex flex-wrap gap-2">
                                @if ($alert['action'])
                                    <x-ui.btn size="xs" variant="primary" wire:click="{{ $alert['action']['method'] }}({{ $alert['action']['arg'] }})">{{ $alert['action']['label'] }}</x-ui.btn>
                                @endif
                                @if ($alert['route'] && \Illuminate\Support\Facades\Route::has($alert['route']))
                                    <x-ui.btn size="xs" :href="route($alert['route'], $alert['params'])" wire:navigate>{{ __('Go') }}</x-ui.btn>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
            @empty
                <div class="flex items-center gap-3 rounded-xl bg-green-500/10 p-3">
                    <x-ui.icon name="check-circle" class="size-6 text-green-600" />
                    <x-ui.text size="sm">{{ __('Everything is in place. Nothing needs your attention.') }}</x-ui.text>
                </div>
            @endforelse
          </div>
        </x-ui.card>
    </div>

    {{-- Postęp sezonu: kroki od utworzenia do zakończenia, pełna lista kontrolna pod linkiem --}}
    @php($progress = $this->seasonProgress)
    @if ($progress['season'])
        <x-ui.card class="space-y-4 max-lg:order-2">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2">
                    <x-ui.heading size="lg">{{ $progress['season']->title }}</x-ui.heading>
                    <x-ui.badge size="sm" :color="$progress['season']->status->color()">{{ $progress['season']->status->label() }}</x-ui.badge>
                </div>
                <x-ui.btn size="sm" variant="ghost" icon="clipboard-document-check" :href="route('dashboard.checklist', ['season' => $progress['season']->id])" wire:navigate>
                    {{ __('Full checklist') }}
                </x-ui.btn>
            </div>
            <ol class="grid grid-cols-2 gap-2 sm:grid-cols-3 sm:gap-3 lg:grid-cols-6">
                @foreach ($progress['steps'] as $item)
                    <li class="flex items-center gap-2 rounded-xl border p-3 {{ $item['done'] ? 'border-green-200 bg-green-50 dark:border-green-500/30 dark:bg-green-500/10' : 'border-ui-line' }}">
                        <x-ui.icon :name="$item['done'] ? 'check-circle' : 'minus-circle'" class="{{ $item['done'] ? 'text-green-600' : 'text-zinc-400' }} size-5 shrink-0" />
                        <div class="min-w-0">
                            <div class="text-sm font-medium">{{ $item['label'] }}</div>
                            @if ($item['detail'])
                                <div class="text-xs tabular-nums text-ui-muted">{{ $item['detail'] }}</div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>
        </x-ui.card>
    @endif
</div>
