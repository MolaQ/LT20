<?php

use App\Models\AuditLog;
use App\Support\Audit;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $event = '';

    #[Url(except: '')]
    public string $dateFrom = '';

    #[Url(except: '')]
    public string $dateTo = '';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    public function render(): View
    {
        return $this->view()->title(__('Change log'));
    }

    #[Computed]
    public function logs()
    {
        $direction = $this->sortDirection === 'asc' ? 'asc' : 'desc';

        return AuditLog::query()
            ->with(['actor:id,name', 'target:id,name'])
            ->when(array_key_exists($this->event, Audit::events()), fn($q) => $q->where('event', $this->event))
            ->when($this->isDate($this->dateFrom), fn($q) => $q->whereDate('created_at', '>=', $this->dateFrom))
            ->when($this->isDate($this->dateTo), fn($q) => $q->whereDate('created_at', '<=', $this->dateTo))
            ->when($this->search !== '', function ($q) {
                $term = '%' . $this->search . '%';

                $q->where(function ($q) use ($term) {
                    $q->where('description', 'like', $term)
                        ->orWhere('actor_name', 'like', $term)
                        ->orWhere('target_name', 'like', $term)
                        ->orWhere('properties', 'like', $term);
                });
            })
            ->orderBy('created_at', $direction)
            ->orderBy('id', $direction)
            ->paginate(15, pageName: 'logsPage');
    }

    private function isDate(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value);
    }

    public function sort(): void
    {
        $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        $this->resetPage('logsPage');
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'event', 'dateFrom', 'dateTo');
        $this->resetPage('logsPage');
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'event', 'dateFrom', 'dateTo'], true)) {
            $this->resetPage('logsPage');
        }
    }

    /** Lista zmienionych pól: [etykieta, było, jest]. */
    public function changes(AuditLog $log): array
    {
        $old = $log->properties['old'] ?? [];
        $new = $log->properties['new'] ?? [];
        $rows = [];

        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
            $before = $this->format($old[$key] ?? null);
            $after = $this->format($new[$key] ?? null);

            if ($before !== $after) {
                $rows[] = [$this->fieldLabel($key), $before, $after];
            }
        }

        return $rows;
    }

    private function fieldLabel(string $key): string
    {
        return match ($key) {
            'team_name' => __('Team name'),
            'roles' => __('Roles'),
            'number' => __('Season number'),
            'slogan' => __('Slogan'),
            'sponsor_name' => __('Sponsor name'),
            'sponsor_url' => __('Sponsor website'),
            'sponsor_logo' => __('Sponsor logo'),
            'status' => __('Status'),
            default => $key,
        };
    }

    private function format(mixed $value): string
    {
        if (is_array($value)) {
            return $value === [] ? '—' : implode(', ', $value);
        }

        return ($value === null || $value === '') ? '—' : (string) $value;
    }
};
?>

<div class="flex h-full w-full flex-1 flex-col gap-6">

    {{-- Baner (2.12.2026): zmiany dziś, w 7 dni i najaktywniejsza osoba tygodnia --}}
    @php
        $logToday = \App\Models\AuditLog::where('created_at', '>=', now()->startOfDay())->count();
        $logWeek = \App\Models\AuditLog::where('created_at', '>=', now()->subDays(7))->count();
        $topActor = \App\Models\AuditLog::with('actor:id,name')->where('created_at', '>=', now()->subDays(7))->whereNotNull('actor_id')
            ->selectRaw('actor_id, count(*) as total')->groupBy('actor_id')->orderByDesc('total')->first();
    @endphp
    <x-admin-hero :title="__('Change log')" icon="clipboard-document-list" :subtitle="__('Who changed what, and when.')">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-3">
            <x-admin-hero-stat :label="__('Today')" :value="$logToday" />
            <x-admin-hero-stat :label="__('In 7 days')" :value="$logWeek" />
            <x-admin-hero-stat :label="__('Most active this week')" :value="$topActor?->actor?->name ?? '—'" class="col-span-2 lg:col-span-1 [&_b]:truncate [&_b]:text-xl sm:[&_b]:text-2xl" />
        </div>
    </x-admin-hero>

    {{-- Filtry --}}
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <div class="lg:col-span-2">
            <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass"
                :placeholder="__('Search by user, team or description...')" clearable />
        </div>

        <x-ui.select wire:model.live="event">
            <x-ui.select.option value="">{{ __('All events') }}</x-ui.select.option>
            @foreach (\App\Support\Audit::events() as $key => $label)
                <x-ui.select.option :value="$key">{{ $label }}</x-ui.select.option>
            @endforeach
        </x-ui.select>

        <x-ui.input type="date" wire:model.live="dateFrom" :aria-label="__('From')" />
        <x-ui.input type="date" wire:model.live="dateTo" :aria-label="__('To')" />
    </div>

    @if ($search !== '' || $event !== '' || $dateFrom !== '' || $dateTo !== '')
        <div>
            <x-ui.btn size="sm" variant="ghost" icon="x-mark" wire:click="resetFilters">
                {{ __('Clear filters') }}
            </x-ui.btn>
        </div>
    @endif

    {{-- Tabela --}}
    <x-ui.table :paginate="$this->logs">
        <x-ui.table.columns>
            <x-ui.table.column sortable sorted direction="{{ $sortDirection }}" wire:click="sort">
                {{ __('When') }}
            </x-ui.table.column>
            <x-ui.table.column>{{ __('Event') }}</x-ui.table.column>
            <x-ui.table.column>{{ __('Done by') }}</x-ui.table.column>
            <x-ui.table.column>{{ __('Concerns') }}</x-ui.table.column>
            <x-ui.table.column>{{ __('Details') }}</x-ui.table.column>
            <x-ui.table.column class="hidden xl:table-cell">{{ __('IP address') }}</x-ui.table.column>
        </x-ui.table.columns>

        <x-ui.table.rows>
            @forelse ($this->logs as $log)
                <x-ui.table.row :key="'log-'.$log->id">
                    <x-ui.table.cell class="whitespace-nowrap text-ui-muted">
                        {{ $log->created_at?->format('Y-m-d H:i:s') }}
                    </x-ui.table.cell>

                    <x-ui.table.cell>
                        <x-ui.badge size="sm" :color="\App\Support\Audit::color($log->event)">
                            {{ \App\Support\Audit::label($log->event) }}
                        </x-ui.badge>
                    </x-ui.table.cell>

                    <x-ui.table.cell>{{ $log->actor?->name ?? $log->actor_name ?? '—' }}</x-ui.table.cell>
                    <x-ui.table.cell>{{ $log->target?->name ?? $log->target_name ?? '—' }}</x-ui.table.cell>

                    <x-ui.table.cell>
                        <div class="space-y-1 text-sm">
                            @if ($log->description)
                                <div>{{ $log->description }}</div>
                            @endif

                            @foreach ($this->changes($log) as [$label, $before, $after])
                                <div class="flex flex-wrap items-baseline gap-x-2 text-xs">
                                    <span class="text-ui-muted">{{ $label }}:</span>
                                    <span class="text-zinc-400 line-through">{{ $before }}</span>
                                    <span>&rarr;</span>
                                    <span class="font-medium">{{ $after }}</span>
                                </div>
                            @endforeach
                        </div>
                    </x-ui.table.cell>

                    <x-ui.table.cell class="hidden text-ui-muted xl:table-cell">{{ $log->ip_address }}</x-ui.table.cell>
                </x-ui.table.row>
            @empty
                <x-ui.table.row>
                    <x-ui.table.cell colspan="6" class="py-10 text-center text-ui-muted">
                        {{ __('No log entries match your filters.') }}
                    </x-ui.table.cell>
                </x-ui.table.row>
            @endforelse
        </x-ui.table.rows>
    </x-ui.table>
</div>