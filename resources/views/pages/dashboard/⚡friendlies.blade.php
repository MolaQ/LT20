<?php

use App\Models\Friendly;
use App\Models\Matchday;
use App\Models\User;
use App\Support\Audit;
use App\Support\Friendlies;
use App\Support\FriendlyPairing;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Sparingi w panelu (11.12.2026, tylko Admin): najbliższa kolejka ze sparingami, lista zespołów graczy w kolejności listy
 * sezonu (bieżące wyniki) z liczbą wolnych miejsc na sparing, pulą i umówionymi sparingami, oraz ręczne umawianie
 * sparingu dwóch graczy albo gracza z botem (od razu przyjęty, obaj dostają powiadomienie) i odwoływanie przed gwizdkiem.
 */
new class extends Component {
    public ?int $homeId = null;

    /** Rywal: id gracza albo 0 = najlepszy wolny bot. */
    public ?int $awayId = null;

    public string $search = '';

    public function render(): View
    {
        return $this->view()->title(__('Friendlies'));
    }

    #[Computed]
    public function matchday(): ?Matchday
    {
        return Friendlies::nextMatchday();
    }

    /**
     * Zespoły graczy w kolejności listy sezonu: numer, gracz, wolne miejsca, pula, sparingi kolejki, powód blokady.
     *
     * @return list<array{no: int, user: User, open: int, pool: bool, friendlies: \Illuminate\Support\Collection<int, Friendly>, blocker: ?string}>
     */
    #[Computed]
    public function teams(): array
    {
        $md = $this->matchday;
        if (! $md) {
            return [];
        }
        $list = FriendlyPairing::rank($md->season_id);
        $users = User::whereIn('id', array_keys($list))->get()->keyBy('id');
        $friendlies = Friendly::with(['challenger:id,name,team_name', 'opponent:id,name,team_name', 'opponentBot:id,name'])
            ->where('matchday_id', $md->id)->whereIn('status', [Friendly::PENDING, Friendly::ACCEPTED])->get();

        $out = [];
        foreach ($list as $userId => $no) {
            $user = $users->get($userId);
            if (! $user) {
                continue;
            }
            $out[] = [
                'no' => $no,
                'user' => $user,
                'open' => count(Friendlies::openSets($userId, $md)),
                'pool' => (bool) $user->friendly_pool,
                'friendlies' => $friendlies->filter(fn (Friendly $f) => in_array($userId, [(int) $f->challenger_id, (int) $f->opponent_id], true))->values(),
                'blocker' => Friendlies::blocker($user, $md),
            ];
        }

        return $out;
    }

    /** @return list<array{no: int, user: User, open: int, pool: bool, friendlies: \Illuminate\Support\Collection<int, Friendly>, blocker: ?string}> */
    #[Computed]
    public function filtered(): array
    {
        $q = mb_strtolower(trim($this->search));

        return $q === '' ? $this->teams : array_values(array_filter($this->teams, fn (array $t) => str_contains(mb_strtolower(Friendlies::teamName($t['user'])), $q)));
    }

    /** Umawia sparing: dwóch graczy (od razu przyjęty) albo gracz z najlepszym wolnym botem. */
    public function arrange(): void
    {
        abort_unless(auth()->user()?->hasRole('Admin'), 403);
        $md = $this->matchday;
        $home = $this->homeId ? User::find($this->homeId) : null;
        if (! $md || ! $home || $this->awayId === null) {
            $this->dispatch('ui-toast', text: __('Choose both teams.'), variant: 'danger');

            return;
        }

        try {
            if ($this->awayId === 0) {
                $friendly = FriendlyPairing::withBot($home, $md);
                if (! $friendly) {
                    throw new DomainException(__('No bot with a free slot, or the team has no room.'));
                }
            } else {
                $away = User::findOrFail($this->awayId);
                $friendly = Friendlies::challenge($home, $md, $away);
                if ($friendly->status === Friendly::PENDING) {
                    Friendlies::accept($friendly, $away);
                    Friendlies::notifyAssigned($away, $friendly->refresh());
                }
                Friendlies::notifyAssigned($home, $friendly);
            }
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', text: $e->getMessage(), variant: 'danger');

            return;
        }

        Audit::log('friendlies.arranged', $home, [], ['friendly' => $friendly->id], $friendly->refresh()->loadMissing(['challenger', 'opponent', 'opponentBot'])->rivalName($home->id));
        $this->reset('homeId', 'awayId');
        unset($this->teams, $this->filtered);
        $this->dispatch('ui-toast', text: __('Friendly arranged.'), variant: 'success');
    }

    /** Odwołuje sparing przed gwizdkiem kolejki (nierozliczony). */
    public function cancelFriendly(int $id): void
    {
        abort_unless(auth()->user()?->hasRole('Admin'), 403);
        $friendly = Friendly::find($id);
        if (! $friendly || $friendly->settled_at !== null || ! $this->matchday || $friendly->matchday_id !== $this->matchday->id) {
            return;
        }
        $friendly->update(['status' => Friendly::CANCELLED]);
        Audit::log('friendlies.cancelled', $friendly->challenger, [], ['friendly' => $friendly->id]);
        unset($this->teams, $this->filtered);
        $this->dispatch('ui-toast', text: __('Friendly cancelled.'), variant: 'success');
    }
}; ?>

<div class="space-y-6">
    <div>
        <x-ui.heading size="xl">{{ __('Friendlies') }}</x-ui.heading>
        <x-ui.text class="text-sm">
            @if ($this->matchday)
                {{ __('Matchday :number', ['number' => $this->matchday->number]) }} · {{ __('kick-off :time', ['time' => $this->matchday->kickoff_at?->timezone(config('app.timezone'))->format('d.m H:i')]) }}
            @else
                {{ __('No open matchday for friendlies.') }}
            @endif
        </x-ui.text>
    </div>

    @if (! Friendlies::on())
        <x-ui.callout variant="warning">{{ __('Friendlies are turned off.') }}</x-ui.callout>
    @endif

    @if ($this->matchday)
        {{-- Umawianie --}}
        <x-ui.card class="space-y-3">
            <x-ui.heading>{{ __('Arrange a friendly') }}</x-ui.heading>
            <div class="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                <label class="space-y-1 text-sm">
                    <span class="font-medium">{{ __('Team') }}</span>
                    <select wire:model.live="homeId" class="w-full rounded-lg border border-ui-line bg-ui-surface px-3 py-2 text-sm">
                        <option value="">—</option>
                        @foreach ($this->teams as $t)
                            @if ($t['open'] > 0)
                                <option value="{{ $t['user']->id }}">#{{ $t['no'] }} {{ Friendlies::teamName($t['user']) }} ({{ $t['open'] }})</option>
                            @endif
                        @endforeach
                    </select>
                </label>
                <label class="space-y-1 text-sm">
                    <span class="font-medium">{{ __('Rival') }}</span>
                    <select wire:model.live="awayId" class="w-full rounded-lg border border-ui-line bg-ui-surface px-3 py-2 text-sm">
                        <option value="">—</option>
                        <option value="0">{{ __('The best free bot') }}</option>
                        @foreach ($this->teams as $t)
                            @if ($t['open'] > 0 && $t['user']->id !== $homeId)
                                <option value="{{ $t['user']->id }}">#{{ $t['no'] }} {{ Friendlies::teamName($t['user']) }} ({{ $t['open'] }})</option>
                            @endif
                        @endforeach
                    </select>
                </label>
                <x-ui.button variant="primary" wire:click="arrange">{{ __('Arrange') }}</x-ui.button>
            </div>
            <x-ui.text class="text-xs">{{ __('The friendly is accepted at once and both teams get a notification. In brackets: free friendly slots in this matchday.') }}</x-ui.text>
        </x-ui.card>

        {{-- Zespoły --}}
        <x-ui.card class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <x-ui.heading>{{ __('Teams') }} <span class="font-normal text-ui-muted">({{ count($this->teams) }})</span></x-ui.heading>
                <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search')" class="max-w-xs" />
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-[11px] font-semibold uppercase tracking-wide text-ui-muted">
                        <tr>
                            <th class="px-2 py-1.5 text-right">#</th>
                            <th class="px-2 py-1.5">{{ __('Team') }}</th>
                            <th class="px-2 py-1.5 text-center" title="{{ __('Free friendly slots in this matchday') }}">{{ __('Free slots') }}</th>
                            <th class="px-2 py-1.5 text-center">{{ __('Pool') }}</th>
                            <th class="px-2 py-1.5">{{ __('Friendlies in this matchday') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-ui-line">
                        @forelse ($this->filtered as $t)
                            <tr wire:key="fteam-{{ $t['user']->id }}">
                                <td class="px-2 py-1.5 text-right tabular-nums text-ui-muted">{{ $t['no'] }}.</td>
                                <td class="px-2 py-1.5">
                                    <span class="flex items-center gap-1.5">
                                        <x-crest :team="$t['user']" :size="18" />
                                        <a href="{{ route('team.show', $t['user']) }}" wire:navigate class="font-semibold hover:text-club hover:underline">{{ Friendlies::teamName($t['user']) }}</a>
                                    </span>
                                    @if ($t['blocker'] && $t['open'] === 0)
                                        <span class="block text-[11px] text-ui-muted">{{ $t['blocker'] }}</span>
                                    @endif
                                </td>
                                <td class="px-2 py-1.5 text-center">
                                    <span class="{{ $t['open'] > 0 ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/20 dark:text-emerald-200' : 'bg-ui-raised text-ui-muted' }} rounded-full px-2 py-0.5 text-xs font-bold tabular-nums">{{ $t['open'] }}</span>
                                </td>
                                <td class="px-2 py-1.5 text-center">{{ $t['pool'] ? '✓' : '' }}</td>
                                <td class="px-2 py-1.5">
                                    <span class="flex flex-wrap gap-1.5">
                                        @foreach ($t['friendlies'] as $f)
                                            <span class="inline-flex items-center gap-1 rounded-md bg-ui-raised px-2 py-0.5 text-xs" wire:key="ff-{{ $t['user']->id }}-{{ $f->id }}">
                                                {{ $f->rivalName($t['user']->id) }}
                                                <span class="text-ui-muted">{{ $f->status === Friendly::PENDING ? '('.__('waiting').')' : '' }}</span>
                                                <button type="button" wire:click="cancelFriendly({{ $f->id }})" wire:confirm="{{ __('Cancel this friendly?') }}" class="text-red-600 hover:underline" title="{{ __('Cancel') }}">×</button>
                                            </span>
                                        @endforeach
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-2 py-4 text-center text-ui-muted">{{ __('No teams.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-ui.card>
    @endif
</div>
