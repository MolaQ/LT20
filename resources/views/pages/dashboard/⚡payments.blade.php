<?php

use App\Actions\Payments\CompletePayment;
use App\Models\Payment;
use App\Models\SupporterRank;
use App\Models\User;
use App\Support\Audit;
use App\Support\Supporters;
use App\Support\Premium;
use App\Support\PremiumSettings;
use App\Support\Przelewy24;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Wpłaty i premium (etap 15): lista wpłat (Przelewy24 i ręczne), dopisanie wpłaty (np. przelew na konto),
 * zaksięgowanie wiszącej wpłaty, ręczne nadanie albo odebranie premium oraz podgląd rankingu wspierających
 * (suma wpłat z 12 miesięcy). Tylko Admin.
 */
new class extends Component {
    use WithPagination;

    #[Url(as: 'status', except: '')]
    public string $status = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    // Sortowanie listy wpłat (14.12.2026): data, gracz, rodzaj, kwota, status.
    #[Url(except: 'date')]
    public string $sort = 'date';

    #[Url(except: 'desc')]
    public string $dir = 'desc';

    private const SORTS = ['date', 'player', 'kind', 'amount', 'status'];

    public function sortBy(string $column): void
    {
        if (! in_array($column, self::SORTS, true)) {
            return;
        }
        // Data i kwota od razu od największych, reszta alfabetycznie.
        $this->dir = $this->sort === $column ? ($this->dir === 'asc' ? 'desc' : 'asc') : (in_array($column, ['date', 'amount'], true) ? 'desc' : 'asc');
        $this->sort = $column;
        $this->resetPage();
    }

    // Wybór gracza w oknach (wpłata, premium).
    public string $userSearch = '';
    public ?int $userId = null;

    // Nowa wpłata.
    public string $kind = Payment::KIND_SUPPORT;
    public string $plan = 'month';
    public string $amount = '';
    public string $paidAt = '';
    public string $note = '';

    /** Źródło wpłaty wpisywanej w panelu (Payment::MANUAL_SOURCES). */
    public string $source = 'manual';

    // Premium ręcznie.
    public string $premiumUntil = '';

    // Ustawienia premium (23.12.2026): zamiast PREMIUM_FREE i PREMIUM_WELCOME_DAYS w .env.
    public bool $premiumFree = false;
    public string $welcomeDays = '';

    // Hurtowe przedłużenie premium: o ile dni i komu (Premium::BULK_SCOPES).
    public string $bulkDays = '30';
    public string $bulkScope = 'welcome';

    // Księgowanie wiszącej wpłaty.
    public ?int $completeId = null;

    /**
     * Rangi wspierających do edycji: id (null = nowa), nazwa, próg w złotych i kolor.
     *
     * @var list<array{id: int|null, name: string, threshold: string, color: string}>
     */
    public array $ranks = [];

    public function mount(): void
    {
        $this->loadRanks();
        $this->premiumFree = Premium::free();
        $this->welcomeDays = (string) (int) config('premium.welcome_days', 0);
    }

    public function render(): View
    {
        return $this->view()->title(__('Payments'));
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function payments()
    {
        $term = trim($this->search);

        $dir = $this->dir === 'asc' ? 'asc' : 'desc';
        $query = Payment::with('user:id,name,email,team_name', 'creator:id,name')
            ->when($this->status !== '', fn($q) => $q->where('status', $this->status))
            ->when($term !== '', fn($q) => $q->whereHas('user', fn($u) => $u->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%")->orWhere('team_name', 'like', "%{$term}%")));

        match ($this->sort) {
            'player' => $query->orderBy(\App\Models\User::select('name')->whereColumn('users.id', 'payments.user_id')->limit(1), $dir),
            'kind' => $query->orderBy('kind', $dir)->orderBy('plan', $dir),
            'amount' => $query->orderBy('amount', $dir),
            'status' => $query->orderBy('status', $dir),
            default => $query->orderByRaw('coalesce(paid_at, created_at) ' . $dir),
        };

        return $query->orderByDesc('id')->paginate(25);
    }

    /**
     * Liczby do banera (2.12.2026): wpływy z tego i poprzedniego miesiąca, wiszące wpłaty i wspierający z 12 miesięcy.
     *
     * @return array{month: int, previous: int, pending: int, payers: int}
     */
    #[Computed]
    public function money(): array
    {
        $paid = Payment::where('status', 'paid');

        return [
            'month' => (int) (clone $paid)->where('paid_at', '>=', now()->startOfMonth())->sum('amount'),
            'previous' => (int) (clone $paid)->whereBetween('paid_at', [now()->subMonthNoOverflow()->startOfMonth(), now()->startOfMonth()])->sum('amount'),
            'pending' => Payment::where('status', 'pending')->count(),
            'payers' => (int) (clone $paid)->where('paid_at', '>=', now()->subYear())->distinct()->count('user_id'),
        ];
    }

    #[Computed]
    public function premiumUsers()
    {
        return User::where('premium_until', '>', now())->orderBy('premium_until')->get(['id', 'name', 'email', 'team_name', 'premium_until']);
    }

    /** Ranking wspierających na dziś: 15 pierwszych (suma wpłat z 12 miesięcy). */
    #[Computed]
    public function supporters()
    {
        $ranking = Supporters::ranking()->take(15);
        $users = User::whereIn('id', $ranking->pluck('user_id'))->get(['id', 'name', 'team_name'])->keyBy('id');

        return $ranking->map(fn($row) => $row + ['user' => $users->get($row['user_id'])]);
    }

    #[Computed]
    public function userResults()
    {
        $term = trim($this->userSearch);

        if (mb_strlen($term) < 2) {
            return collect();
        }

        return User::where(fn($q) => $q->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%")->orWhere('team_name', 'like', "%{$term}%"))
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'name', 'email', 'team_name', 'premium_until']);
    }

    #[Computed]
    public function selectedUser(): ?User
    {
        return $this->userId ? User::find($this->userId) : null;
    }

    public function pickUser(int $id): void
    {
        $this->userId = $id;
        $this->userSearch = '';
        unset($this->selectedUser, $this->userResults);

        $this->premiumUntil = Premium::isActive($this->selectedUser) && $this->selectedUser->premium_until ? $this->selectedUser->premium_until->format('Y-m-d') : now()->addDays(30)->format('Y-m-d');
    }

    /* ==================================================================
     | WPŁATY
     * ================================================================*/

    public function openPayment(): void
    {
        $this->reset('userSearch', 'userId', 'amount', 'note', 'source');
        $this->kind = Payment::KIND_SUPPORT;
        $this->plan = 'month';
        $this->paidAt = now()->format('Y-m-d');
        $this->resetValidation();

        $this->dispatch('ui-sheet', name: 'payment-form');
    }

    public function updatedPlan(): void
    {
        $this->amount = isset(Premium::PLANS[$this->plan]) ? (string) (Premium::PLANS[$this->plan][0] / 100) : $this->amount;
    }

    public function updatedKind(): void
    {
        if ($this->kind === Payment::KIND_PREMIUM) {
            $this->updatedPlan();
        }
    }

    /** Wpłata spoza Przelewy24 (np. przelew na konto): od razu opłacona, przedłuża premium jak wpłata online. */
    public function savePayment(CompletePayment $complete): void
    {
        $this->validate([
            // Kawka z buycoffee.to bez konta trafia na ścianę jako „Anonimowy kibol”.
            'userId' => [$this->source === 'buycoffee' ? 'nullable' : 'required', 'exists:users,id'],
            'kind' => ['required', 'in:' . Payment::KIND_PREMIUM . ',' . Payment::KIND_SUPPORT],
            'plan' => ['required_if:kind,' . Payment::KIND_PREMIUM, 'nullable', 'in:' . implode(',', array_keys(Premium::PLANS))],
            'amount' => ['required', 'numeric', 'min:1', 'max:100000'],
            'paidAt' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
            'source' => ['required', 'in:' . implode(',', Payment::MANUAL_SOURCES)],
        ], [], [
            'userId' => __('Player'),
            'amount' => __('Amount'),
            'paidAt' => __('Payment date'),
        ]);

        $amount = (int) round((float) str_replace(',', '.', $this->amount) * 100);
        $isPremium = $this->kind === Payment::KIND_PREMIUM;

        $payment = Payment::create([
            'user_id' => $this->userId,
            'kind' => $this->kind,
            'plan' => $isPremium ? $this->plan : null,
            'amount' => $amount,
            'status' => Payment::PENDING,
            'source' => $this->source,
            // Kawka z buycoffee.to to tylko dobrowolne wsparcie (13.11.2026) i nigdy nie nalicza premium,
            // tak samo każda wpłata przy premium dla wszystkich.
            'premium_days' => Premium::free() || $this->source === 'buycoffee' ? 0 : ($isPremium ? Premium::PLANS[$this->plan][1] : Premium::daysFor($amount)),
            // Dzisiejsza data z bieżącą godziną, wcześniejsza na koniec dnia (kolejność w rankingu wspierających).
            'paid_at' => Carbon::parse($this->paidAt)->isToday() ? now() : Carbon::parse($this->paidAt)->endOfDay(),
            'note' => $this->note ?: null,
            'created_by' => auth()->id(),
        ]);

        $complete->handle($payment);

        $this->dispatch('ui-sheet', name: 'payment-form', open: false);
        $this->clearCaches();
        $this->dispatch('ui-toast', variant: 'success', text: __('Payment saved.'));
    }

    /** Wisząca wpłata online (np. powiadomienie z P24 nie dotarło, a pieniądze są na koncie). */
    public function confirmComplete(int $id): void
    {
        $this->completeId = Payment::where('status', '!=', Payment::PAID)->findOrFail($id)->id;

        $this->dispatch('ui-sheet', name: 'confirm-complete');
    }

    public function complete(CompletePayment $complete): void
    {
        $payment = Payment::where('status', '!=', Payment::PAID)->findOrFail((int) $this->completeId);
        $payment->update(['note' => trim(($payment->note ? $payment->note . ' ' : '') . __('Confirmed by :name', ['name' => auth()->user()->name]))]);

        $complete->handle($payment);

        $this->dispatch('ui-sheet', name: 'confirm-complete', open: false);
        $this->reset('completeId');
        $this->clearCaches();
        $this->dispatch('ui-toast', variant: 'success', text: __('Payment confirmed.'));
    }

    /* ==================================================================
     | PREMIUM RĘCZNIE
     * ================================================================*/

    public function openPremium(?int $userId = null): void
    {
        $this->reset('userSearch', 'userId', 'premiumUntil');
        $this->resetValidation();

        if ($userId) {
            $this->pickUser($userId);
        }

        $this->dispatch('ui-sheet', name: 'premium-form');
    }

    /** Ustawia datę końca premium (dzień włącznie). Data w przeszłości odbiera premium. */
    public function savePremium(): void
    {
        $this->validate(
            ['userId' => ['required', 'exists:users,id'], 'premiumUntil' => ['required', 'date']],
            [],
            ['userId' => __('Player'), 'premiumUntil' => __('Premium until')],
        );

        $user = User::findOrFail($this->userId);
        $old = $user->premium_until?->toDateTimeString();
        $until = Carbon::parse($this->premiumUntil)->endOfDay();

        Premium::setUntil($user, $until->isFuture() ? $until : now());

        Audit::log('premium.manual', $user, ['premium_until' => $old], ['premium_until' => $user->premium_until?->toDateTimeString()]);

        $this->dispatch('ui-sheet', name: 'premium-form', open: false);
        $this->clearCaches();
        $this->dispatch('ui-toast', variant: 'success', text: __('Premium saved.'));
    }

    /* ==================================================================
     | USTAWIENIA PREMIUM I PRZEDŁUŻENIE HURTEM
     * ================================================================*/

    public function savePremiumSettings(): void
    {
        $this->validate(
            ['welcomeDays' => ['required', 'integer', 'min:0', 'max:' . PremiumSettings::MAX_WELCOME_DAYS]],
            [],
            ['welcomeDays' => __('Premium days on the start')],
        );

        $old = ['free' => Premium::free(), 'welcome_days' => (int) config('premium.welcome_days', 0)];
        PremiumSettings::save($this->premiumFree, (int) $this->welcomeDays);
        Audit::log('premium.settings', null, $old, ['free' => $this->premiumFree, 'welcome_days' => (int) $this->welcomeDays]);

        $this->dispatch('ui-toast', variant: 'success', text: __('Premium settings saved.'));
    }

    /** Liczba kont, którym przycisk przedłuży premium (podgląd w oknie). */
    #[Computed]
    public function bulkCount(): int
    {
        return in_array($this->bulkScope, Premium::BULK_SCOPES, true) ? Premium::bulkQuery($this->bulkScope)->count() : 0;
    }

    public function openBulk(): void
    {
        $this->bulkDays = '30';
        $this->bulkScope = 'welcome';
        $this->resetValidation();
        unset($this->bulkCount);

        $this->dispatch('ui-sheet', name: 'premium-bulk');
    }

    public function extendBulk(): void
    {
        $this->validate(
            ['bulkDays' => ['required', 'integer', 'min:1', 'max:365'], 'bulkScope' => ['required', 'in:' . implode(',', Premium::BULK_SCOPES)]],
            [],
            ['bulkDays' => __('Days'), 'bulkScope' => __('Who')],
        );

        $count = Premium::extendMany($this->bulkScope, (int) $this->bulkDays);

        $this->dispatch('ui-sheet', name: 'premium-bulk', open: false);
        $this->clearCaches();
        $this->dispatch('ui-toast', variant: 'success', text: trans_choice('Premium extended for :count player.|Premium extended for :count players.', $count, ['count' => $count]));
    }

    public ?int $revokeId = null;

    public function confirmRevoke(int $userId): void
    {
        $this->revokeId = User::findOrFail($userId)->id;

        $this->dispatch('ui-sheet', name: 'confirm-revoke');
    }

    public function revokePremium(): void
    {
        $user = User::findOrFail((int) $this->revokeId);
        $old = $user->premium_until?->toDateTimeString();

        Premium::setUntil($user, now());
        Audit::log('premium.manual', $user, ['premium_until' => $old], ['premium_until' => null]);

        $this->dispatch('ui-sheet', name: 'confirm-revoke', open: false);
        $this->reset('revokeId');
        $this->clearCaches();
        $this->dispatch('ui-toast', text: __('Premium revoked.'));
    }

    /* ==================================================================
     | RANGI WSPIERAJĄCYCH
     * ================================================================*/

    public function addRank(): void
    {
        $this->ranks[] = ['id' => null, 'name' => '', 'threshold' => '', 'color' => '#3b82f6'];
    }

    public function removeRank(int $index): void
    {
        unset($this->ranks[$index]);
        $this->ranks = array_values($this->ranks);
    }

    /** Zapis rang: usuwa brakujące, zmienia istniejące, dodaje nowe. */
    public function saveRanks(): void
    {
        $this->validate([
            'ranks.*.name' => ['required', 'string', 'max:40'],
            'ranks.*.threshold' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'ranks.*.color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ], [], [
            'ranks.*.name' => __('Rank name'),
            'ranks.*.threshold' => __('From'),
            'ranks.*.color' => __('Colour'),
        ]);

        $old = SupporterRank::orderBy('threshold')->get(['name', 'threshold', 'color'])->toArray();
        $keep = [];
        foreach ($this->ranks as $row) {
            $values = [
                'name' => trim($row['name']),
                'threshold' => (int) round((float) str_replace(',', '.', $row['threshold']) * 100),
                'color' => strtolower($row['color']),
            ];
            $rank = $row['id'] ? SupporterRank::find($row['id']) : null;
            if ($rank) {
                $rank->update($values);
            } else {
                $rank = SupporterRank::create($values);
            }
            $keep[] = $rank->id;
        }
        SupporterRank::whereNotIn('id', $keep)->delete();

        Audit::log('supporter_ranks.saved', null, ['ranks' => $old], ['ranks' => SupporterRank::orderBy('threshold')->get(['name', 'threshold', 'color'])->toArray()]);
        \Illuminate\Support\Once::flush();

        $this->loadRanks();
        $this->dispatch('ui-toast', variant: 'success', text: __('Ranks saved.'));
    }

    private function loadRanks(): void
    {
        $this->ranks = SupporterRank::orderBy('threshold')->orderBy('id')->get()
            ->map(fn(SupporterRank $r) => ['id' => $r->id, 'name' => $r->name, 'threshold' => (string) ($r->threshold / 100), 'color' => $r->color])
            ->values()->all();
    }

    private function clearCaches(): void
    {
        unset($this->payments, $this->premiumUsers, $this->supporters, $this->selectedUser, $this->userResults, $this->bulkCount);
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    {{-- Baner: wpływy miesiąca (zmiana do poprzedniego), wiszące wpłaty, premium i wspierający --}}
    @php
        $money = $this->money;
        $change = $money['previous'] > 0 ? (int) round(($money['month'] - $money['previous']) * 100 / $money['previous']) : null;
    @endphp
    <x-admin-hero :title="__('Payments')" icon="banknotes"
        :subtitle="__('Premium and support payments. Online payments come from Przelewy24, others you add by hand.')">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <x-admin-hero-stat :label="__('This month') . ($change !== null ? ' · ' . ($change >= 0 ? '▲' : '▼') . ' ' . abs($change) . '%' : '')"
                :value="\App\Models\Payment::money($money['month'])" tone="good" />
            <x-admin-hero-stat :label="__('Pending')" :value="$money['pending']" :tone="$money['pending'] > 0 ? 'warn' : null" />
            <x-admin-hero-stat :label="__('Premium now')" :value="$this->premiumUsers->count()" />
            <x-admin-hero-stat :label="__('Supporters in 12 months')" :value="$money['payers']" />
        </div>
        <div class="flex flex-wrap gap-2">
            <button type="button" wire:click="openPayment"
                class="inline-flex items-center gap-1.5 rounded-xl bg-(--club-accent) px-3 py-2 text-sm font-bold text-(--club-deep) transition hover:brightness-105">
                <x-ui.icon name="plus" variant="mini" class="size-4" />{{ __('Add payment') }}
            </button>
            <button type="button" wire:click="openPremium"
                class="inline-flex items-center gap-1.5 rounded-xl bg-white/10 px-3 py-2 text-sm font-semibold ring-1 ring-white/15 transition hover:bg-white/20">
                <x-ui.icon name="sparkles" variant="mini" class="size-4" />{{ __('Grant premium') }}
            </button>
            <button type="button" wire:click="openBulk"
                class="inline-flex items-center gap-1.5 rounded-xl bg-white/10 px-3 py-2 text-sm font-semibold ring-1 ring-white/15 transition hover:bg-white/20">
                <x-ui.icon name="user-group" variant="mini" class="size-4" />{{ __('Extend premium for many') }}
            </button>
        </div>
    </x-admin-hero>

    @if (!\App\Support\Przelewy24::configured())
        <x-ui.callout variant="warning" icon="exclamation-triangle">
            <p>
                {{ __('Przelewy24 is not configured: set P24_MERCHANT_ID, P24_POS_ID, P24_CRC and P24_API_KEY in .env.') }}
            </p>
        </x-ui.callout>
    @endif

    <div class="grid gap-6 xl:grid-cols-[1fr_22rem]">
        {{-- Lista wpłat --}}
        <div class="space-y-3">
            <div class="flex flex-col gap-3 rounded-2xl border border-ui-line bg-ui-surface p-3">
                <div class="w-full sm:w-64">
                    <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" clearable
                        :placeholder="__('Search by player...')" />
                </div>
                <x-ui.filter-pills model="status" :value="$status" :label="__('Status')" class="w-full"
                    :options="['' => __('All statuses'), 'paid' => __('Paid'), 'pending' => __('Pending'), 'failed' => __('Failed')]" />
            </div>

            <x-ui.table :paginate="$this->payments">
                <x-ui.table.columns>
                    @foreach (['date' => [__('Date'), 'start'], 'player' => [__('Player'), 'start'], 'kind' => [__('Type'), 'start'], 'amount' => [__('Amount'), 'end'], 'status' => [__('Status'), 'start']] as $key => [$label, $align])
                        <x-ui.table.column :align="$align" sortable :sorted="$sort === $key" :direction="$dir" wire:click="sortBy('{{ $key }}')">{{ $label }}</x-ui.table.column>
                    @endforeach
                    <x-ui.table.column></x-ui.table.column>
                </x-ui.table.columns>

                <x-ui.table.rows>
                    @forelse ($this->payments as $payment)
                        <x-ui.table.row :key="$payment->id">
                            <x-ui.table.cell class="whitespace-nowrap text-sm">
                                {{ ($payment->paid_at ?? $payment->created_at)->format('d.m.Y H:i') }}
                            </x-ui.table.cell>
                            <x-ui.table.cell>
                                <div class="flex items-center gap-2">
                                    @if ($payment->user)
                                        <x-crest :user-id="$payment->user->id" :size="26" />
                                    @endif
                                    <div class="min-w-0">
                                        <div class="truncate text-sm font-medium">{{ $payment->user?->name ?? __('Anonymous kibol') }}</div>
                                        <div class="truncate text-xs text-ui-muted">{{ $payment->user?->email }}</div>
                                    </div>
                                </div>
                            </x-ui.table.cell>
                            <x-ui.table.cell class="text-sm">
                                {{ $payment->kindLabel() }}
                                @if ($payment->plan)
                                    ({{ \App\Support\Premium::labels()[$payment->plan] ?? $payment->plan }})
                                @endif
                                <div class="text-xs text-ui-muted">
                                    {{ $payment->sourceLabel() }}{{ $payment->source !== 'p24' && $payment->creator ? ': ' . $payment->creator->name : '' }}
                                    @if ($payment->premium_days > 0)
                                        &middot; {{ trans_choice(':count day|:count days', $payment->premium_days, ['count' => $payment->premium_days]) }}
                                    @endif
                                </div>
                                @if ($payment->note)
                                    <div class="text-xs text-zinc-400">{{ $payment->note }}</div>
                                @endif
                            </x-ui.table.cell>
                            <x-ui.table.cell align="end" class="whitespace-nowrap font-bold tabular-nums">{{ $payment->amountLabel() }}</x-ui.table.cell>
                            <x-ui.table.cell>
                                <x-ui.badge size="sm" :color="$payment->statusColor()">{{ $payment->statusLabel() }}</x-ui.badge>
                            </x-ui.table.cell>
                            <x-ui.table.cell align="end">
                                @if ($payment->status !== 'paid')
                                    <x-ui.btn size="xs" icon="check" wire:click="confirmComplete({{ $payment->id }})">
                                        {{ __('Confirm') }}
                                    </x-ui.btn>
                                @endif
                            </x-ui.table.cell>
                        </x-ui.table.row>
                    @empty
                        <x-ui.table.row>
                            <x-ui.table.cell colspan="6" class="py-10 text-center text-ui-muted">{{ __('No payments yet.') }}</x-ui.table.cell>
                        </x-ui.table.row>
                    @endforelse
                </x-ui.table.rows>
            </x-ui.table>
        </div>

        <div class="space-y-6">
            {{-- Ustawienia premium: zamiast PREMIUM_FREE i PREMIUM_WELCOME_DAYS w .env --}}
            <x-ui.card class="space-y-3">
                <div>
                    <x-ui.heading>{{ __('Premium settings') }}</x-ui.heading>
                    <x-ui.text class="text-xs">{{ __('Saved here they take the place of the values from the .env file.') }}</x-ui.text>
                </div>
                <x-ui.switch wire:model="premiumFree" :label="__('Premium free for everyone')"
                    :description="__('Every logged in player has premium, payments are only support and the price list is hidden.')" />
                <div>
                    <x-ui.input type="number" step="1" min="0" max="{{ \App\Support\PremiumSettings::MAX_WELCOME_DAYS }}" wire:model="welcomeDays"
                        :label="__('Premium days on the start')" :suffix="__('days')" />
                    <x-ui.error name="welcomeDays" />
                    <x-ui.text class="mt-1 text-xs">{{ __('A new account gets them after confirming the e-mail address. 0 = no gift. Players who already joined keep their date: extend it with Extend premium for many.') }}</x-ui.text>
                </div>
                <div class="flex justify-end">
                    <x-ui.btn size="sm" variant="primary" wire:click="savePremiumSettings">{{ __('Save') }}</x-ui.btn>
                </div>
            </x-ui.card>

            {{-- Premium --}}
            <x-ui.card class="space-y-3">
                <x-ui.heading>{{ __('Active premium') }} ({{ $this->premiumUsers->count() }})</x-ui.heading>
                @forelse ($this->premiumUsers as $user)
                    <div class="flex items-center gap-2 text-sm" wire:key="premium-{{ $user->id }}">
                        <span class="min-w-0 flex-1 truncate">{{ $user->team_name ?: $user->name }}</span>
                        <span class="text-xs text-ui-muted">{{ $user->premium_until->format('d.m.Y') }}</span>
                        <x-ui.btn size="xs" variant="ghost" icon="pencil" wire:click="openPremium({{ $user->id }})"
                            :aria-label="__('Edit')" />
                        <x-ui.btn size="xs" variant="ghost" icon="x-mark" wire:click="confirmRevoke({{ $user->id }})"
                            :aria-label="__('Revoke premium')" />
                    </div>
                @empty
                    <x-ui.text class="text-sm">{{ __('Nobody has premium now.') }}</x-ui.text>
                @endforelse
            </x-ui.card>

            {{-- Najwięksi wspierający --}}
            <x-ui.card class="space-y-3">
                <div>
                    <x-ui.heading>{{ __('Top supporters') }}</x-ui.heading>
                    <x-ui.text class="text-xs">{{ __('Payments in the last 12 months.') }}</x-ui.text>
                </div>
                @forelse ($this->supporters as $row)
                    <div class="flex items-center gap-2 text-sm" wire:key="supporter-{{ $row['user_id'] }}">
                        <span class="w-6 text-right tabular-nums text-ui-muted">{{ $loop->iteration }}.</span>
                        <span class="min-w-0 flex-1 truncate">{{ $row['user']?->team_name ?: $row['user']?->name }}</span>
                        <span class="tabular-nums">{{ \App\Models\Payment::money($row['total']) }}</span>
                    </div>
                @empty
                    <x-ui.text class="text-sm">{{ __('No payments in the last 12 months.') }}</x-ui.text>
                @endforelse
            </x-ui.card>

            {{-- Rangi wspierających: próg sumy z 12 miesięcy i kolor tła przy nazwie drużyny --}}
            <x-ui.card class="space-y-3">
                <div>
                    <x-ui.heading>{{ __('Supporter ranks') }}</x-ui.heading>
                    <x-ui.text class="text-xs">{{ __('Total of payments in the last 12 months. The colour is the light background next to the team name.') }}</x-ui.text>
                </div>
                @foreach ($ranks as $i => $rank)
                    <div class="flex items-start gap-2" wire:key="rank-{{ $rank['id'] ?? 'new-' . $i }}">
                        <input type="color" wire:model.live="ranks.{{ $i }}.color" class="mt-0.5 size-9 shrink-0 cursor-pointer rounded-lg border-0 bg-transparent p-0" aria-label="{{ __('Colour') }}">
                        <div class="min-w-0 flex-1">
                            <x-ui.input wire:model="ranks.{{ $i }}.name" maxlength="40" :aria-label="__('Rank name')" />
                            <x-ui.error name="ranks.{{ $i }}.name" />
                        </div>
                        <div class="w-24 shrink-0">
                            <x-ui.input type="number" step="1" min="1" wire:model="ranks.{{ $i }}.threshold" suffix="zł" :aria-label="__('From')" />
                            <x-ui.error name="ranks.{{ $i }}.threshold" />
                        </div>
                        <x-ui.btn size="sm" variant="ghost" icon="trash" wire:click="removeRank({{ $i }})" :aria-label="__('Delete')" />
                    </div>
                @endforeach
                <div class="flex flex-wrap justify-between gap-2">
                    <x-ui.btn size="sm" variant="ghost" icon="plus" wire:click="addRank">{{ __('Add rank') }}</x-ui.btn>
                    <x-ui.btn size="sm" variant="primary" wire:click="saveRanks">{{ __('Save') }}</x-ui.btn>
                </div>
            </x-ui.card>
        </div>
    </div>

    <x-ui.modal name="payment-form" class="w-full md:w-[30rem]">
        <div class="space-y-4">
            <x-ui.heading size="lg">{{ __('Add payment') }}</x-ui.heading>
            <x-ui.text class="text-sm">{{ __('For example a bank transfer or a coffee on buycoffee.to. The payment is saved as paid. A bank transfer extends premium, a coffee never does.') }}</x-ui.text>

            @include('partials.payments-user-picker')

            <x-ui.radio.group wire:model.live="source" :label="__('Source')" variant="segmented">
                <x-ui.radio value="manual" :label="__('By hand')" />
                <x-ui.radio value="buycoffee" label="buycoffee.to" />
            </x-ui.radio.group>
            @if ($source === 'buycoffee' && !$userId)
                <x-ui.text class="text-xs">{{ __('Without a player the coffee appears on the supporters wall as an anonymous kibol.') }}</x-ui.text>
            @endif

            <x-ui.radio.group wire:model.live="kind" :label="__('Type')" variant="segmented">
                <x-ui.radio value="support" :label="__('Support')" />
                <x-ui.radio value="premium" :label="__('Premium')" />
            </x-ui.radio.group>

            @if ($kind === 'premium')
                <x-ui.select wire:model.live="plan" :label="__('Plan')">
                    @foreach (\App\Support\Premium::PLANS as $key => [$price, $days])
                        <x-ui.select.option :value="$key">
                            {{ \App\Support\Premium::labels()[$key] }} ({{ \App\Models\Payment::money($price) }})
                        </x-ui.select.option>
                    @endforeach
                </x-ui.select>
            @endif

            <div class="grid grid-cols-2 gap-3">
                <x-ui.input type="number" step="0.01" min="1" wire:model="amount" :label="__('Amount')" suffix="zł" />
                <x-ui.input type="date" wire:model="paidAt" :label="__('Payment date')" />
            </div>
            <x-ui.input wire:model="note" :label="__('Note')" />

            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="primary" wire:click="savePayment">{{ __('Save') }}</x-ui.btn>
            </div>
        </div>
    </x-ui.modal>

    <x-ui.modal name="premium-form" class="w-full md:w-[30rem]">
        <div class="space-y-4">
            <x-ui.heading size="lg">{{ __('Grant premium') }}</x-ui.heading>
            <x-ui.text class="text-sm">{{ __('Premium lasts until the end of the chosen day. A past date revokes it.') }}</x-ui.text>

            @include('partials.payments-user-picker')

            <x-ui.input type="date" wire:model="premiumUntil" :label="__('Premium until')" />

            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="primary" wire:click="savePremium">{{ __('Save') }}</x-ui.btn>
            </div>
        </div>
    </x-ui.modal>

    <x-ui.modal name="premium-bulk" class="w-full md:w-[30rem]">
        <div class="space-y-4">
            <x-ui.heading size="lg">{{ __('Extend premium for many') }}</x-ui.heading>
            <x-ui.text class="text-sm">{{ __('Valid premium is extended from its end date, expired premium from today. Unlimited premium and banned players are skipped.') }}</x-ui.text>

            <x-ui.radio.group wire:model.live="bulkScope" :label="__('Who')">
                <x-ui.radio value="welcome" :label="__('With premium on the start')" />
                <x-ui.radio value="players" :label="__('All players')" />
            </x-ui.radio.group>

            <div>
                <x-ui.input type="number" step="1" min="1" max="365" wire:model="bulkDays" :label="__('Extend by')" :suffix="__('days')" />
                <x-ui.error name="bulkDays" />
            </div>

            <x-ui.callout icon="information-circle">
                <p>{{ trans_choice('This extends premium for :count player.|This extends premium for :count players.', $this->bulkCount, ['count' => $this->bulkCount]) }}</p>
            </x-ui.callout>

            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="primary" wire:click="extendBulk" wire:loading.attr="disabled" wire:target="extendBulk">{{ __('Extend premium') }}</x-ui.btn>
            </div>
        </div>
    </x-ui.modal>

    <x-ui.modal name="confirm-revoke" class="w-full md:w-[28rem]">
        <div class="space-y-4">
            <x-ui.heading size="lg">{{ __('Revoke premium') }}</x-ui.heading>
            <x-ui.text>{{ __('Revoke premium?') }}</x-ui.text>
            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.hold-btn icon="no-symbol" x-on:held="$wire.revokePremium()">{{ __('Revoke premium') }}</x-ui.hold-btn>
            </div>
        </div>
    </x-ui.modal>

    <x-ui.modal name="confirm-complete" class="w-full md:w-[28rem]">
        <div class="space-y-4">
            <x-ui.heading size="lg">{{ __('Confirm payment') }}</x-ui.heading>
            <x-ui.text>{{ __('Mark this payment as paid? Check first that the money is in the account. Premium will be extended.') }}</x-ui.text>
            <div class="flex justify-end gap-2">
                <x-ui.modal.close>
                    <x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn>
                </x-ui.modal.close>
                <x-ui.btn variant="primary" wire:click="complete">{{ __('Confirm') }}</x-ui.btn>
            </div>
        </div>
    </x-ui.modal>
</div>
