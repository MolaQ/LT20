<?php

use App\Models\User;
use App\Support\XAccounts;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Konta graczy na X (14.12.2026, App\Support\XAccounts): osoba z uprawnieniem x-verify wpisuje zweryfikowany login,
 * a posty z kolejki publikacji na X oznaczają graczy z grafiki. Zgoda gracza (domyślnie tak, wyłącza w profilu)
 * widoczna przy każdym koncie: bez zgody gracz nie jest oznaczany, nawet ze zweryfikowanym kontem.
 */
new class extends Component
{
    use WithPagination;

    public string $search = '';

    /** Filtr: all, verified (z kontem X), blocked (wyłączona zgoda). */
    public string $show = 'all';

    /** Sortowanie (14.12.2026): team, handle, verified, consent; kierunek asc/desc. */
    public string $sort = 'handle';

    public string $dir = 'asc';

    private const SORTS = ['team', 'handle', 'verified', 'consent'];

    public function sortBy(string $column): void
    {
        if (! in_array($column, self::SORTS, true)) {
            return;
        }
        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage(pageName: 'xPage');
    }

    /** @var array<int, string> wpisywane loginy: user_id => login */
    public array $handles = [];

    public function mount(): void
    {
        abort_unless(XAccounts::canVerify(auth()->user()), 403);
    }

    public function render(): View
    {
        // Pola loginów na tej stronie listy wypełnione zapisanymi loginami (puste pole i „Zapisz” = usunięcie).
        foreach ($this->users->items() as $user) {
            $this->handles[$user->id] ??= (string) $user->x_handle;
        }

        return $this->view()->title(__('X accounts'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage(pageName: 'xPage');
    }

    public function updatedShow(): void
    {
        $this->resetPage(pageName: 'xPage');
    }

    /** @return array{verified: int, mentionable: int, blocked: int} */
    #[Computed]
    public function stats(): array
    {
        return [
            'verified' => User::whereNotNull('x_handle')->count(),
            'mentionable' => User::whereNotNull('x_handle')->where('x_mentions', true)->count(),
            'blocked' => User::where('x_mentions', false)->count(),
        ];
    }

    #[Computed]
    public function users()
    {
        $q = trim($this->search);

        return User::query()
            ->whereNotNull('team_name')
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('team_name', 'like', '%'.$q.'%')->orWhere('name', 'like', '%'.$q.'%')->orWhere('x_handle', 'like', '%'.ltrim($q, '@').'%')))
            ->when($this->show === 'verified', fn ($w) => $w->whereNotNull('x_handle'))
            ->when($this->show === 'blocked', fn ($w) => $w->where('x_mentions', false))
            ->when($this->sort === 'team', fn ($w) => $w->orderBy('team_name', $this->dir))
            // Login: najpierw z kontem (alfabetycznie), puste na końcu niezależnie od kierunku.
            ->when($this->sort === 'handle', fn ($w) => $w->orderByRaw('x_handle is null')->orderBy('x_handle', $this->dir))
            ->when($this->sort === 'verified', fn ($w) => $w->orderByRaw('x_verified_at is null')->orderBy('x_verified_at', $this->dir))
            ->when($this->sort === 'consent', fn ($w) => $w->orderBy('x_mentions', $this->dir))
            ->orderBy('team_name')
            ->paginate(20, pageName: 'xPage');
    }

    public function save(int $id): void
    {
        abort_unless(XAccounts::canVerify(auth()->user()), 403);
        $user = User::findOrFail($id);
        $handle = XAccounts::normalize($this->handles[$id] ?? '');
        if ($handle !== '' && ! XAccounts::valid($handle)) {
            $this->addError('handles.'.$id, __('An X login has up to 15 letters, digits or underscores.'));

            return;
        }
        $taken = $handle !== '' ? User::whereKeyNot($id)->whereRaw('lower(x_handle) = ?', [mb_strtolower($handle)])->first() : null;
        if ($taken) {
            $this->addError('handles.'.$id, __('This X account is already assigned to :team.', ['team' => $taken->team_name ?: $taken->name]));

            return;
        }
        XAccounts::verify($user, $handle, auth()->user());
        unset($this->handles[$id], $this->stats, $this->users);
        $this->dispatch('ui-toast', variant: 'success', text: $handle !== '' ? __('X account @:handle verified.', ['handle' => $handle]) : __('X account removed.'));
    }
}; ?>

@php
    $verifiers = User::whereIn('id', collect($this->users->items())->pluck('x_verified_by')->filter()->unique())->pluck('name', 'id');
@endphp

<div class="flex w-full flex-col gap-6">
    <x-admin-hero :title="__('X accounts')" icon="link"
        :subtitle="__('Enter the X login of a player you have verified. Posts from the X publishing queue then tag players from the graphic: @login, in random order, at most :max and only as many as fit in the post.', ['max' => XAccounts::MAX_MENTIONS])">
        <div class="grid grid-cols-3 gap-2">
            <x-admin-hero-stat :label="__('Verified accounts')" :value="$this->stats['verified']" />
            <x-admin-hero-stat :label="__('Can be tagged')" :value="$this->stats['mentionable']" />
            <x-admin-hero-stat :label="__('Tagging turned off')" :value="$this->stats['blocked']" :tone="$this->stats['blocked'] > 0 ? 'warn' : null" />
        </div>
    </x-admin-hero>

    <x-ui.callout icon="shield-check">
        {{ __('Every player agrees to be tagged by default and can turn it off in the profile. A player who turned it off is never tagged, even with a verified account.') }}
    </x-ui.callout>

    <x-ui.card>
        <div class="flex flex-col gap-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap gap-1.5">
                    @foreach (['all' => __('All'), 'verified' => __('With an X account'), 'blocked' => __('Tagging turned off')] as $key => $label)
                        <button type="button" wire:click="$set('show', '{{ $key }}')" @class([
                            'rounded-full px-3 py-1.5 text-xs font-bold transition',
                            'bg-club text-club-ink' => $show === $key,
                            'bg-ui-raised text-ui-muted hover:text-ui-ink' => $show !== $key,
                        ])>{{ $label }}</button>
                    @endforeach
                </div>
                <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Team, player or @login')" class="max-w-xs" />
            </div>

            <x-ui.table :paginate="$this->users">
                <x-ui.table.columns>
                    @foreach ([['team', __('Team'), 'start'], ['handle', __('X account'), 'start'], ['verified', __('Verified by'), 'start'], ['consent', __('Consent to tagging'), 'center']] as [$key, $label, $align])
                        <x-ui.table.column :align="$align" sortable :sorted="$sort === $key" :direction="$dir" wire:click="sortBy('{{ $key }}')">{{ $label }}</x-ui.table.column>
                    @endforeach
                </x-ui.table.columns>
                <x-ui.table.rows>
                    @forelse ($this->users as $user)
                        <x-ui.table.row :key="'x-'.$user->id">
                            <x-ui.table.cell>
                                <span class="flex items-center gap-2">
                                    <x-crest :team="$user" :size="22" />
                                    <span class="min-w-0">
                                        <span class="block truncate font-semibold">{{ $user->team_name }}</span>
                                        <span class="block truncate text-xs text-ui-muted">{{ $user->name }}</span>
                                    </span>
                                </span>
                            </x-ui.table.cell>
                            <x-ui.table.cell>
                                <form wire:submit="save({{ $user->id }})" class="flex items-center gap-1.5">
                                    <span class="text-ui-muted">@</span>
                                    <input type="text" maxlength="40" wire:model="handles.{{ $user->id }}" placeholder="{{ __('login') }}"
                                        class="w-36 rounded-lg border border-ui-line bg-ui-surface px-2 py-1 text-sm">
                                    <button type="submit" class="rounded-lg bg-ui-raised px-2.5 py-1 text-xs font-bold hover:text-club">{{ __('Save') }}</button>
                                    @if ($user->x_handle)
                                        <a href="https://x.com/{{ $user->x_handle }}" target="_blank" rel="noopener" class="text-ui-muted hover:text-club" title="{{ __('Open on X') }}">
                                            <x-ui.icon name="link" variant="micro" class="size-4" />
                                        </a>
                                    @endif
                                </form>
                                @error('handles.'.$user->id)
                                    <span class="mt-1 block text-xs text-red-600">{{ $message }}</span>
                                @enderror
                            </x-ui.table.cell>
                            <x-ui.table.cell class="text-xs text-ui-muted">
                                @if ($user->x_verified_at)
                                    {{ $verifiers[$user->x_verified_by] ?? '—' }} · {{ $user->x_verified_at->translatedFormat('j M Y') }}
                                @else
                                    —
                                @endif
                            </x-ui.table.cell>
                            <x-ui.table.cell align="center">
                                @if ($user->x_mentions)
                                    <x-ui.badge color="green" icon="check">{{ __('Agrees') }}</x-ui.badge>
                                @else
                                    <x-ui.badge color="red" icon="x-mark">{{ __('Turned off') }}</x-ui.badge>
                                @endif
                            </x-ui.table.cell>
                        </x-ui.table.row>
                    @empty
                        <x-ui.table.row><x-ui.table.cell colspan="4" align="center" class="py-6 text-ui-muted">{{ __('No players.') }}</x-ui.table.cell></x-ui.table.row>
                    @endforelse
                </x-ui.table.rows>
            </x-ui.table>
        </div>
    </x-ui.card>
</div>
