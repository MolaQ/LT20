<?php

use App\Enums\RoleName;
use App\Models\User;
use App\Support\Roster;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Spatie\Permission\Models\Role;

new class extends Component {
    use WithPagination;

    public const ADMIN_ROLE = RoleName::Admin->value;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $roleFilter = '';

    #[Url(except: 'name')]
    public string $sortBy = 'name';

    #[Url(except: 'asc')]
    public string $sortDirection = 'asc';

    // Edytowany użytkownik
    public ?int $userId = null;
    public string $userName = '';
    /** @var array<int, string> nazwy zaznaczonych ról */
    public array $selected = [];

    /** @var array<int, string> id zaznaczonych kont do akcji zbiorczych (zdjęcie bana, zdjęcie Inactive) */
    public array $checked = [];

    // Konto na X (20.12.2026): login wpisywany od razu z listy użytkowników, bez osobnej strony „Konta X”.
    public ?int $xUserId = null;
    public string $xName = '';
    public string $xHandle = '';

    public function render(): View
    {
        return $this->view()->title(__('Users'));
    }

    /* ------------------------------------------------------------------
     | Dane
     * ----------------------------------------------------------------*/

    #[Computed]
    public function stats(): array
    {
        return [
            'users' => User::count(),
            'withoutRole' => User::doesntHave('roles')->count(),
            'unverified' => User::whereNull('email_verified_at')->count(),
            'admins' => User::whereHas('roles', fn($q) => $q->where('name', self::ADMIN_ROLE))->count(),
            // Nowy wygląd (2.12.2026): aktywni w ostatnich 7 dniach, teraz na stronie (5 minut) i nowi w tym tygodniu.
            'active' => User::where('last_seen_at', '>=', now()->subDays(7))->count(),
            'online' => User::where('last_seen_at', '>=', now()->subMinutes(5))->count(),
            'new' => User::where('created_at', '>=', now()->subDays(7))->count(),
        ];
    }

    #[Computed]
    public function roles()
    {
        return Role::orderBy('name')->get(['id', 'name']);
    }

    /** Konta pasujące do wyszukiwarki (imię, e-mail, nazwa drużyny) i filtra ról. */
    private function filtered()
    {
        return User::query()
            ->when($this->search !== '', function ($q) {
                $term = '%' . $this->search . '%';
                $q->where(fn($q) => $q->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('team_name', 'like', $term)
                    ->orWhere('x_handle', 'like', '%' . ltrim($this->search, '@') . '%'));
            })
            // Konta na X (20.12.2026): ze zweryfikowanym loginem albo z wyłączoną zgodą na oznaczanie.
            ->when($this->roleFilter === '__x', fn($q) => $q->whereNotNull('x_handle'))
            ->when($this->roleFilter === '__xoff', fn($q) => $q->where('x_mentions', false))
            ->when($this->roleFilter === '__none', fn($q) => $q->doesntHave('roles'))
            ->when($this->roleFilter === '__unverified', fn($q) => $q->whereNull('email_verified_at'))
            // Porzucili grę (App\Support\Comeback): do ręcznego maila „wróć do gry”.
            ->when($this->roleFilter === '__away', fn($q) => $q->whereIn('id', \App\Support\Comeback::away()->select('id')))
            ->when($this->roleFilter !== '' && !str_starts_with($this->roleFilter, '__'), fn($q) => $q->whereHas('roles', fn($r) => $r->where('name', $this->roleFilter)));
    }

    #[Computed]
    public function users()
    {
        return $this->filtered()
            ->with('roles:id,name')
            ->withCount('roles')
            ->orderBy($this->safeSortBy(), $this->safeDirection())
            ->paginate(10, pageName: 'usersPage');
    }

    /** Liczba kont pasujących do filtra (przycisk „zaznacz wszystkie z filtra”). */
    #[Computed]
    public function filteredCount(): int
    {
        return $this->filtered()->count();
    }

    /* ------------------------------------------------------------------
     | Sortowanie i filtry
     * ----------------------------------------------------------------*/

    private function sortableColumns(): array
    {
        return ['name', 'email', 'roles_count', 'created_at', 'last_seen_at'];
    }

    private function safeSortBy(): string
    {
        return in_array($this->sortBy, $this->sortableColumns(), true) ? $this->sortBy : 'name';
    }

    private function safeDirection(): string
    {
        return $this->sortDirection === 'desc' ? 'desc' : 'asc';
    }

    public function sort(string $column): void
    {
        if (!in_array($column, $this->sortableColumns(), true)) {
            return;
        }

        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }

        $this->resetPage('usersPage');
    }

    public function updatedSearch(): void
    {
        $this->resetPage('usersPage');
    }

    public function updatedRoleFilter(): void
    {
        $this->resetPage('usersPage');
        $this->checked = [];
    }

    /* ------------------------------------------------------------------
     | Akcje zbiorcze: zdjęcie bana albo statusu Inactive z zaznaczonych kont
     * ----------------------------------------------------------------*/

    /** Zaznacza wszystkie konta pasujące do filtra (ze wszystkich stron listy). */
    public function checkAllFiltered(): void
    {
        $this->checked = $this->filtered()->pluck('id')->map(fn($id) => (string) $id)->all();
    }

    public function clearChecked(): void
    {
        $this->checked = [];
    }

    /**
     * Zdejmuje rolę Banned albo Inactive z zaznaczonych kont. Konto bez innej roli dostaje User,
     * więc wraca do gry (nowy gracz trafia do Ligi podwórkowej, Roster::syncUser).
     */
    public function releaseRole(string $role): void
    {
        $this->authorizeAdmin();

        if (!in_array($role, \App\Support\Players::BLOCKING_ROLES, true)) {
            return;
        }

        $ids = array_map('intval', $this->checked);
        $users = User::whereIn('id', $ids)->whereHas('roles', fn($q) => $q->where('name', $role))->get();
        $added = 0;

        foreach ($users as $user) {
            $added += \App\Support\BlockingRoles::lift($user, $role, __('Bulk action'));
        }

        $this->checked = [];
        unset($this->users, $this->stats, $this->filteredCount);

        $this->dispatch('ui-toast', text: trans_choice(':role removed from :count account.|:role removed from :count accounts.', $users->count(), ['role' => $role]), variant: 'success');
        if ($added > 0) {
            $this->dispatch('ui-toast', text: __('Added to the season list: :count.', ['count' => $added]), variant: 'success');
        }
    }

    /* ------------------------------------------------------------------
     | Przypisywanie ról
     * ----------------------------------------------------------------*/

    public function edit(int $id): void
    {
        $this->authorizeAdmin();

        $user = User::with('roles:id,name')->findOrFail($id);

        $this->userId = $user->id;
        $this->userName = $user->name;
        $this->selected = $user->roles->pluck('name')->all();
        $this->resetValidation();

        $this->dispatch('ui-sheet', name: 'user-roles');
    }

    public function save(): void
    {
        $this->authorizeAdmin();

        $this->validate([
            'selected' => ['array'],
            'selected.*' => ['string', 'exists:roles,name'],
        ]);

        $user = User::findOrFail($this->userId);

        $hadAdmin = $user->hasRole(self::ADMIN_ROLE);
        $keepsAdmin = in_array(self::ADMIN_ROLE, $this->selected, true);

        if ($hadAdmin && !$keepsAdmin) {
            if ($user->is(auth()->user())) {
                $this->addError('selected', __('You cannot remove your own Admin role.'));

                return;
            }

            if (User::role(self::ADMIN_ROLE)->count() <= 1) {
                $this->addError('selected', __('At least one Admin must remain.'));

                return;
            }
        }

        // Przywrócenie nieaktywnego gracza: nadanie mu innej roli zdejmuje rolę Inactive,
        // inaczej dalej by blokowała grę (Players::BLOCKING_ROLES) i nie trafiłby na listę sezonu.
        $inactive = RoleName::Inactive->value;
        if ($user->hasRole($inactive) && in_array($inactive, $this->selected, true) && count($this->selected) > 1) {
            $this->selected = array_values(array_diff($this->selected, [$inactive]));
        }

        $wasPlayer = \App\Support\Players::canPlay($user);
        $wasBanned = $user->hasRole(RoleName::Banned->value);
        $wasInactive = $user->hasRole($inactive);

        $user->syncRoles($this->selected);
        $user->unsetRelation('roles');

        // Przywrócony nieaktywny gracz zaczyna serię kolejek bez typu od zera.
        if ($wasInactive && !$user->hasRole($inactive)) {
            $user->forceFill(['inactivity_reset_at' => now()])->save();
        }

        // Informacje systemowe: nowy gracz albo ban.
        if (!$wasPlayer && \App\Support\Players::canPlay($user)) {
            \App\Support\SystemFeed::record('players', ':name joined the game', ['name' => $user->team_name ?: $user->name], 'team.show', ['user' => $user->id], $user->id);
        }
        if (!$wasBanned && $user->hasRole(RoleName::Banned->value)) {
            \App\Support\SystemFeed::record('moderation', ':name was banned', ['name' => $user->name], null, [], $user->id);
        }

        // Rola decyduje o udziale w zabawie: gracz (bez bana) trafia na listy sezonów,
        // a zbanowany albo bez roli traci miejsce na rzecz bota (patrz App\Support\Roster).
        $roster = Roster::syncUser($user);

        $this->dispatch('ui-sheet', name: 'user-roles', open: false);
        $this->dispatch('ui-toast', text: __('Roles updated.'), variant: 'success');

        if ($roster['added'] > 0) {
            $this->dispatch('ui-toast', text: __('The player was added to the season list.'), variant: 'success');
        }

        if ($roster['released'] > 0) {
            $this->dispatch('ui-toast', text: __('The player was removed from the season list.'), variant: 'warning');
        }
        $this->resetForm();
    }

    /* ------------------------------------------------------------------
     | Potwierdzenie e-maila kodem: admin widzi kod, może wygenerować nowy albo potwierdzić ręcznie.
     * ----------------------------------------------------------------*/

    /** Nowy kod (bez wysyłki maila), np. gdy gracz dzwoni, że mail nie dotarł. */
    public function newCode(int $id): void
    {
        $this->authorizeAdmin();

        $user = User::findOrFail($id);

        if ($user->hasVerifiedEmail()) {
            return;
        }

        $code = $user->newVerificationCode();
        $this->dispatch('ui-toast', text: __('New code for :name: :code', ['name' => $user->name, 'code' => $code]), variant: 'success');
    }

    /**
     * Kasuje zaznaczone konta bez potwierdzonego maila (np. mail z kodem wrócił jako zły adres).
     * Konta z rolą, miejscem na liście, typami albo wpłatami zostają (App\Support\Unverified::deletable).
     */
    public function deleteUnverified(): void
    {
        $this->authorizeAdmin();

        $users = User::whereIn('id', array_map('intval', $this->checked))->get();
        $deleted = \App\Support\Unverified::delete($users, __('Deleted by the admin: email not confirmed'));

        $this->checked = [];
        unset($this->users, $this->stats, $this->filteredCount);

        $this->dispatch('ui-toast', text: __('Deleted accounts: :count. Accounts with a role, a list place, tips or payments are kept.', ['count' => $deleted]), variant: $deleted > 0 ? 'success' : 'warning');
    }

    /** Mail „wróć do gry” do zaznaczonych kont (App\Support\Comeback): pomija wypisanych i tych, którzy dostali go w ciągu 14 dni. */
    public function sendComeback(): void
    {
        $this->authorizeAdmin();

        $users = User::whereIn('id', array_map('intval', $this->checked))->get();
        $sent = \App\Support\Comeback::send($users);

        $this->checked = [];
        unset($this->users);

        $this->dispatch('ui-toast', text: __('“Come back” emails sent: :sent of :count. Skipped: unconfirmed, unsubscribed or emailed in the last 14 days.', ['sent' => $sent, 'count' => $users->count()]), variant: $sent > 0 ? 'success' : 'warning');
    }

    /** Potwierdza adres bez kodu. */
    public function confirmEmail(int $id): void
    {
        $this->authorizeAdmin();

        $user = User::findOrFail($id);

        if (!$user->hasVerifiedEmail()) {
            $user->confirmEmail();
            event(new \Illuminate\Auth\Events\Verified($user));
        }

        unset($this->stats, $this->users);
        $this->dispatch('ui-toast', text: __('Email of :name confirmed.', ['name' => $user->name]), variant: 'success');
    }

    /* ------------------------------------------------------------------
     | Konto na X (dawniej osobna strona „Konta X”, która zostaje dla osób z samym uprawnieniem x-verify).
     * ----------------------------------------------------------------*/

    public function editX(int $id): void
    {
        $this->authorizeAdmin();

        $user = User::findOrFail($id);
        $this->xUserId = $user->id;
        $this->xName = (string) ($user->team_name ?: $user->name);
        $this->xHandle = (string) $user->x_handle;
        $this->resetValidation();

        $this->dispatch('ui-sheet', name: 'user-x');
    }

    public function saveX(): void
    {
        $this->authorizeAdmin();

        $user = User::findOrFail($this->xUserId);
        $handle = \App\Support\XAccounts::normalize($this->xHandle);
        if ($handle !== '' && ! \App\Support\XAccounts::valid($handle)) {
            $this->addError('xHandle', __('An X login has up to 15 letters, digits or underscores.'));

            return;
        }
        $taken = $handle !== '' ? User::whereKeyNot($user->id)->whereRaw('lower(x_handle) = ?', [mb_strtolower($handle)])->first() : null;
        if ($taken) {
            $this->addError('xHandle', __('This X account is already assigned to :team.', ['team' => $taken->team_name ?: $taken->name]));

            return;
        }

        \App\Support\XAccounts::verify($user, $handle, auth()->user());
        unset($this->users);
        $this->dispatch('ui-sheet', name: 'user-x', open: false);
        $this->dispatch('ui-toast', variant: 'success', text: $handle !== '' ? __('X account @:handle verified.', ['handle' => $handle]) : __('X account removed.'));
        $this->reset('xUserId', 'xName', 'xHandle');
    }

    public function resetForm(): void
    {
        $this->reset('userId', 'userName', 'selected');
        $this->resetValidation();
    }

    /* ------------------------------------------------------------------
     | Akcje Livewire to osobne żądania, więc sprawdzamy uprawnienia w każdej.
     * ----------------------------------------------------------------*/

    private function authorizeAdmin(): void
    {
        abort_unless(auth()->user()?->hasRole(self::ADMIN_ROLE), 403);
    }
};
?>

<div class="flex h-full w-full flex-1 flex-col gap-6" x-on:account-saved.window="$wire.$refresh()">

    {{-- Nagłówek: baner z liczbami kont (kliknięcie w liczbę „bez roli” albo „niepotwierdzone” ustawia filtr) --}}
    <x-admin-hero :title="__('Users')" icon="users" :subtitle="__('Assign roles to the people who use this application.')">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <x-admin-hero-stat :label="__('All users')" :value="$this->stats['users']" />
            <x-admin-hero-stat :label="__('Active in 7 days')" :value="$this->stats['active']"
                :percent="$this->stats['users'] ? $this->stats['active'] * 100 / $this->stats['users'] : 0" />
            <button type="button" wire:click="$set('roleFilter', '__none')" class="text-start">
                <x-admin-hero-stat :label="__('Without a role')" :value="$this->stats['withoutRole']" :tone="$this->stats['withoutRole'] > 0 ? 'warn' : null" class="h-full transition hover:bg-white/[0.12]" />
            </button>
            <button type="button" wire:click="$set('roleFilter', '__unverified')" class="text-start">
                <x-admin-hero-stat :label="__('Email not confirmed')" :value="$this->stats['unverified']" :tone="$this->stats['unverified'] > 0 ? 'warn' : null" class="h-full transition hover:bg-white/[0.12]" />
            </button>
        </div>
        <div class="flex flex-wrap gap-2 text-xs font-semibold">
            <span class="inline-flex items-center gap-1.5 rounded-full bg-white/10 px-3 py-1.5"><span class="size-2 animate-pulse rounded-full bg-emerald-400"></span>{{ trans_choice(':count online now|:count online now', $this->stats['online']) }}</span>
            <span class="rounded-full bg-white/10 px-3 py-1.5">{{ trans_choice(':count new this week|:count new this week', $this->stats['new']) }}</span>
            <span class="rounded-full bg-white/10 px-3 py-1.5">{{ __('Admins') }}: {{ $this->stats['admins'] }}</span>
        </div>
    </x-admin-hero>

    {{-- Wyszukiwarka i filtr --}}
    <div class="flex flex-col gap-3 rounded-2xl border border-ui-line bg-ui-surface p-3 sm:p-4">
        <div class="w-full sm:w-72">
            <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass"
                :placeholder="__('Search by name, email or team...')" clearable />
        </div>

        <x-ui.filter-pills model="roleFilter" :value="$roleFilter" :label="__('Role')" class="w-full"
            :options="['' => __('All roles'), '__none' => __('Without a role'), '__unverified' => __('Email not confirmed'), '__away' => __('Left the game'), '__x' => __('With an X account'), '__xoff' => __('Tagging turned off')] + $this->roles->pluck('name', 'name')->all()" />
    </div>

    {{-- Akcje zbiorcze: zdjęcie bana i statusu Inactive z zaznaczonych kont --}}
    @php
        $checkedCount = count($checked);
    @endphp
    <div @class(['flex flex-wrap items-center gap-2 rounded-2xl border px-3 py-2 transition', 'border-club bg-club/5' => $checkedCount > 0, 'border-ui-line' => $checkedCount === 0])>
        <x-ui.text class="me-2">{{ __('Selected: :count', ['count' => $checkedCount]) }}</x-ui.text>
        <x-ui.btn size="sm" variant="ghost" icon="check" wire:click="checkAllFiltered">
            {{ __('Select all matching (:count)', ['count' => $this->filteredCount]) }}
        </x-ui.btn>
        @if ($checkedCount > 0)
            <x-ui.btn size="sm" variant="ghost" icon="x-mark" wire:click="clearChecked">{{ __('Clear selection') }}</x-ui.btn>
            {{-- Js::from zamiast dyrektywy js w atrybucie komponentu: Livewire brał wtedy resztę szablonu za jej wyrażenie i przekraczał limit wyrażeń regularnych --}}
            <x-ui.btn size="sm" icon="lock-open" x-on:click="$dispatch('confirm-action', { message: {{ \Illuminate\Support\Js::from(__('Remove the ban from the selected accounts?')) }}, run: () => $wire.releaseRole({{ \Illuminate\Support\Js::from(\App\Enums\RoleName::Banned->value) }}) })">{{ __('Remove ban') }}</x-ui.btn>
            <x-ui.btn size="sm" icon="arrow-uturn-left" x-on:click="$dispatch('confirm-action', { message: {{ \Illuminate\Support\Js::from(__('Remove Inactive from the selected accounts?')) }}, run: () => $wire.releaseRole({{ \Illuminate\Support\Js::from(\App\Enums\RoleName::Inactive->value) }}) })">{{ __('Remove Inactive') }}</x-ui.btn>
            <x-ui.btn size="sm" icon="envelope" x-on:click="$dispatch('confirm-action', { message: {{ \Illuminate\Support\Js::from(__('Send the “come back to the game” email to the selected accounts?')) }}, run: () => $wire.sendComeback() })">{{ __('Remind about the game') }}</x-ui.btn>
            {{-- Porzucone rejestracje i złe adresy: kasujemy tylko konta bez potwierdzenia, roli, listy, typów i wpłat --}}
            <x-ui.btn size="sm" variant="danger" icon="trash" x-on:click="$dispatch('confirm-action', { message: {{ \Illuminate\Support\Js::from(__('Delete the selected accounts without a confirmed email? Accounts with a role, a list place, tips or payments are kept. This cannot be undone.')) }}, run: () => $wire.deleteUnverified() })">{{ __('Delete unconfirmed') }}</x-ui.btn>
        @endif
    </div>

    {{-- Tabela użytkowników --}}
    <x-ui.table :paginate="$this->users">
        <x-ui.table.columns>
            <x-ui.table.column class="w-8" />
            <x-ui.table.column sortable :sorted="$sortBy === 'name'" :direction="$sortDirection"
                wire:click="sort('name')">
                {{ __('User') }}
            </x-ui.table.column>
            <x-ui.table.column sortable :sorted="$sortBy === 'email'" :direction="$sortDirection"
                wire:click="sort('email')">
                {{ __('Email') }}
            </x-ui.table.column>
            <x-ui.table.column>{{ __('Email confirmation') }}</x-ui.table.column>
            <x-ui.table.column sortable :sorted="$sortBy === 'roles_count'" :direction="$sortDirection"
                wire:click="sort('roles_count')">
                {{ __('Roles') }}
            </x-ui.table.column>
            <x-ui.table.column>X</x-ui.table.column>
            <x-ui.table.column sortable :sorted="$sortBy === 'created_at'" :direction="$sortDirection"
                wire:click="sort('created_at')">
                {{ __('Joined') }}
            </x-ui.table.column>
            <x-ui.table.column sortable :sorted="$sortBy === 'last_seen_at'" :direction="$sortDirection"
                wire:click="sort('last_seen_at')">
                {{ __('Last seen') }}
            </x-ui.table.column>
            <x-ui.table.column />
        </x-ui.table.columns>

        <x-ui.table.rows>
            @forelse ($this->users as $user)
                <x-ui.table.row :key="'user-'.$user->id">
                    <x-ui.table.cell>
                        <input type="checkbox" wire:model.live="checked" value="{{ $user->id }}" aria-label="{{ __('Select') }}"
                            class="size-4 rounded border-zinc-300 text-lech-700 dark:border-zinc-600">
                    </x-ui.table.cell>
                    <x-ui.table.cell variant="strong">
                        <div class="flex items-center gap-3">
                            {{-- Zielona kropka: na stronie w ostatnich 5 minutach --}}
                            <span class="relative shrink-0">
                                <x-ui.avatar size="sm" :name="$user->name" />
                                @if ($user->last_seen_at?->gt(now()->subMinutes(5)))
                                    <span class="absolute -end-0.5 -bottom-0.5 size-2.5 rounded-full bg-emerald-500 ring-2 ring-ui-surface" title="{{ __('Online now') }}"></span>
                                @endif
                            </span>
                            <div class="min-w-0">
                                <div class="flex items-center gap-2">
                                    <span>{{ $user->name }}</span>
                                    @if ($user->is(auth()->user()))
                                        <x-ui.badge size="sm" color="zinc">{{ __('You') }}</x-ui.badge>
                                    @endif
                                </div>
                                {{-- Nazwa drużyny z linkiem do profilu --}}
                                @if ($user->team_name)
                                    <a href="{{ route('team.show', $user) }}" target="_blank" class="block truncate text-xs font-normal text-ui-muted hover:text-lech-700 hover:underline">{{ $user->team_name }}</a>
                                @else
                                    <span class="block text-xs font-normal text-zinc-400">{{ __('No team name') }}</span>
                                @endif
                            </div>
                        </div>
                    </x-ui.table.cell>
                    <x-ui.table.cell class="text-ui-muted">{{ $user->email }}</x-ui.table.cell>
                    <x-ui.table.cell>
                        @if ($user->email_verified_at)
                            <x-ui.badge size="sm" color="green" icon="check">{{ __('Confirmed') }}</x-ui.badge>
                        @else
                            @php
                                $codeValid = $user->verification_code && $user->verification_code_expires_at?->isFuture();
                            @endphp
                            <div class="flex items-center gap-1">
                                @if ($codeValid)
                                    <span class="rounded bg-amber-100 px-2 py-0.5 font-mono text-sm font-semibold tracking-widest text-amber-800 dark:bg-amber-500/20 dark:text-amber-200"
                                        title="{{ __('Valid until :time', ['time' => $user->verification_code_expires_at->format('d.m H:i')]) }}">{{ $user->verification_code }}</span>
                                @else
                                    <x-ui.badge size="sm" color="zinc">{{ $user->verification_code ? __('Code expired') : __('No code') }}</x-ui.badge>
                                @endif
                                <x-ui.btn variant="ghost" size="xs" icon="arrow-path" wire:click="newCode({{ $user->id }})"
                                    :aria-label="__('New code')" :tooltip="__('New code')" />
                                <x-ui.btn variant="ghost" size="xs" icon="check-badge" wire:click="confirmEmail({{ $user->id }})" wire:confirm="{{ __('Confirm this email without a code?') }}" :aria-label="__('Confirm without a code')"
                                    :tooltip="__('Confirm without a code')" />
                            </div>
                            @if ($user->verification_reminded_at)
                                <div class="mt-0.5 text-xs text-ui-muted">{{ __('Reminder sent :date', ['date' => $user->verification_reminded_at->format('d.m H:i')]) }}</div>
                            @endif
                        @endif
                    </x-ui.table.cell>
                    <x-ui.table.cell>
                        <div class="flex flex-wrap gap-1">
                            @forelse ($user->roles as $role)
                                <x-ui.badge size="sm"
                                    :color="\App\Enums\RoleName::tryFrom($role->name)?->color() ?? 'zinc'">
                                    {{ $role->name }}</x-ui.badge>
                            @empty
                                <span class="text-zinc-400">{{ __('None') }}</span>
                            @endforelse
                        </div>
                    </x-ui.table.cell>
                    {{-- Konto na X: login (stuknięcie = edycja), czerwony znak, gdy gracz wyłączył oznaczanie --}}
                    <x-ui.table.cell class="whitespace-nowrap">
                        <button type="button" wire:click="editX({{ $user->id }})" class="inline-flex items-center gap-1.5 rounded-lg px-1.5 py-1 text-sm hover:bg-ui-raised"
                            title="{{ $user->x_mentions ? __('Edit') : __('Tagging turned off') }}">
                            @if ($user->x_handle)
                                <span class="font-semibold">{{ '@'.$user->x_handle }}</span>
                            @else
                                <span class="text-ui-muted">{{ __('Add') }}</span>
                            @endif
                            @unless ($user->x_mentions)
                                <x-ui.icon name="no-symbol" variant="micro" class="size-4 text-bad" />
                            @endunless
                        </button>
                    </x-ui.table.cell>
                    <x-ui.table.cell class="text-ui-muted">{{ $user->created_at?->format('Y-m-d') }}</x-ui.table.cell>
                    {{-- Ostatnia aktywność: „5 minut temu”, pełna data w podpowiedzi; puste przed pierwszą wizytą po wdrożeniu --}}
                    <x-ui.table.cell class="whitespace-nowrap text-ui-muted">
                        @if ($user->last_seen_at)
                            <span title="{{ $user->last_seen_at->format('Y-m-d H:i') }}">{{ $user->last_seen_at->diffForHumans() }}</span>
                        @else
                            <span title="{{ __('No visit recorded yet') }}">–</span>
                        @endif
                    </x-ui.table.cell>
                    <x-ui.table.cell align="end">
                        <x-ui.btn variant="ghost" size="sm" icon="user" inset="top bottom"
                            x-on:click="$dispatch('user-account', { id: {{ $user->id }} })" :aria-label="__('Edit account')" />
                        <x-ui.btn variant="ghost" size="sm" icon="pencil-square" inset="top bottom"
                            wire:click="edit({{ $user->id }})" :aria-label="__('Edit roles')" />
                    </x-ui.table.cell>
                </x-ui.table.row>
            @empty
                <x-ui.table.row>
                    <x-ui.table.cell colspan="9" class="py-10 text-center text-ui-muted">
                        {{ __('No users match your filters.') }}
                    </x-ui.table.cell>
                </x-ui.table.row>
            @endforelse
        </x-ui.table.rows>
    </x-ui.table>

    {{-- Ręczna edycja konta: nazwa, drużyna, e-mail, hasło (osobny komponent) --}}
    <livewire:pages::dashboard.user-account />

    {{-- Modal: konto na X --}}
    <x-ui.modal name="user-x" class="w-full md:w-[26rem]">
        <form wire:submit="saveX" class="space-y-5">
            <div>
                <x-ui.heading size="lg">{{ __('X account') }}</x-ui.heading>
                <x-ui.text class="mt-1">{{ $xName }}</x-ui.text>
            </div>
            <x-ui.input wire:model="xHandle" :label="__('X login')" placeholder="@login" autocomplete="off" autocapitalize="none" spellcheck="false" />
            <x-ui.text class="text-sm">{{ __('Enter the login of a verified account (also x.com/login). Empty field removes the account.') }}</x-ui.text>
            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost" type="button">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="primary" type="submit">{{ __('Save') }}</x-ui.btn>
            </div>
        </form>
    </x-ui.modal>

    {{-- Modal: role użytkownika --}}
    <x-ui.modal name="user-roles" class="w-full md:w-[30rem]" @close="$wire.resetForm()">
        <form wire:submit="save" class="space-y-6">
            <div>
                <x-ui.heading size="lg">{{ __('Edit roles') }}</x-ui.heading>
                <x-ui.text class="mt-1">{{ $userName }}</x-ui.text>
            </div>

            <div class="space-y-1">
                @if ($this->roles->isEmpty())
                    <x-ui.text>{{ __('No roles yet. Create them in Roles and permissions first.') }}</x-ui.text>
                @else
                    <x-ui.checkbox.group model="selected"
                        class="space-y-3 rounded-lg border border-ui-line p-4 ">
                        @foreach ($this->roles as $role)
                            <x-ui.checkbox wire:key="role-{{ $role->id }}" :value="$role->name"
                                :label="$role->name" />
                        @endforeach
                    </x-ui.checkbox.group>
                @endif

                <x-ui.error name="selected" />
            </div>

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
