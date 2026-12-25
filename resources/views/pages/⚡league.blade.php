<?php

use App\Models\PrivateLeague;
use App\Models\Season;
use App\Support\PrivateLeagues;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Prywatna liga (/ligi/{id}, 25.12.2026, App\Support\PrivateLeagues): tabela członków z punktów gry w wybranym sezonie,
 * link i kod zaproszenia, wyjście z ligi. Założyciel zmienia nazwę, wymienia kod, usuwa członków i całą ligę.
 * Widzą ją tylko członkowie; inni trafiają na stronę zaproszenia, gdy mają link.
 */
new #[Layout('layouts::public')] class extends Component {
    #[Locked]
    public int $leagueId;

    #[Url(as: 'sezon', except: 0)]
    public int $seasonNumber = 0;

    public string $name = '';

    public bool $renaming = false;

    public function mount(string $league): void
    {
        abort_unless(PrivateLeagues::on(), 404);
        $model = PrivateLeague::findOrFail((int) $league);
        abort_unless($model->hasMember(auth()->id()), 404);
        $this->leagueId = $model->id;
        $this->name = $model->name;
    }

    public function render(): View
    {
        return $this->view()->title($this->league()->name);
    }

    public function league(): PrivateLeague
    {
        return PrivateLeague::with('owner')->findOrFail($this->leagueId);
    }

    #[Computed]
    public function season(): ?Season
    {
        if ($this->seasonNumber > 0) {
            foreach (PrivateLeagues::seasons() as $season) {
                if ((int) $season->number === $this->seasonNumber) {
                    return $season;
                }
            }
        }

        return PrivateLeagues::defaultSeason();
    }

    /** @return list<array{user: \App\Models\User, points: int, exact: int, played: int, last: int|null}> */
    #[Computed]
    public function table(): array
    {
        return PrivateLeagues::table($this->league(), $this->season);
    }

    public function isOwner(): bool
    {
        return $this->league()->owner_id === auth()->id();
    }

    public function rename(): void
    {
        $this->act(fn ($user, $league) => PrivateLeagues::rename($user, $league, $this->name), __('Name changed.'));
        $this->renaming = $this->getErrorBag()->has('name');
    }

    public function newInvite(): void
    {
        $this->act(fn ($user, $league) => PrivateLeagues::newInvite($user, $league), __('New invite link ready. The old one no longer works.'));
    }

    public function remove(int $userId): void
    {
        $this->act(fn ($user, $league) => PrivateLeagues::remove($user, $league, $userId), __('Player removed from the league.'));
        unset($this->table);
    }

    public function leave(): void
    {
        if ($this->act(fn ($user, $league) => PrivateLeagues::leave($user, $league), __('You left the league.'))) {
            $this->redirectRoute('leagues', navigate: true);
        }
    }

    public function deleteLeague(): void
    {
        if ($this->act(fn ($user, $league) => PrivateLeagues::delete($user, $league), __('League deleted.'))) {
            $this->redirectRoute('leagues', navigate: true);
        }
    }

    /** Akcja na lidze z komunikatem; błąd z PrivateLeagues jako toast (nazwa: pod polem). */
    private function act(Closure $action, string $done): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }
        try {
            $action($user, $this->league());
            $this->dispatch('ui-toast', variant: 'success', text: $done);

            return true;
        } catch (DomainException $e) {
            $this->addError('name', $e->getMessage());
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());

            return false;
        }
    }
}; ?>

@php
    $league = $this->league();
    $owner = $this->isOwner();
    $me = auth()->id();
    $season = $this->season;
    $seasons = PrivateLeagues::seasons();
    $invite = $league->inviteUrl();
    $shareText = __('Join my league “:name” in :game_name and tip :club matches with me:', ['name' => $league->name]);
@endphp

<div class="flex flex-col gap-3.5">
    <x-page-banner :eyebrow="__('Private league')" :title="$league->name"
        :subtitle="__('Founded by :team · :members', ['team' => PrivateLeagues::teamName($league->owner), 'members' => trans_choice(':count player|:count players', count($this->table), ['count' => count($this->table)])])" />

    <div class="flex flex-wrap items-center gap-2">
        <x-ui.btn size="sm" variant="ghost" icon="chevron-left" :href="route('leagues')" wire:navigate>{{ __('Your leagues') }}</x-ui.btn>
        @if (count($seasons) > 1)
            <span class="ms-auto flex flex-wrap gap-1">
                @foreach ($seasons as $s)
                    <button type="button" wire:click="$set('seasonNumber', {{ (int) $s->number }})" wire:key="ps-{{ $s->id }}"
                        @class(['rounded-full px-3 py-1 text-xs font-semibold transition',
                            'bg-club text-club-ink' => $season && $season->id === $s->id,
                            'bg-ui-raised text-ui-muted hover:text-ui-ink' => ! $season || $season->id !== $s->id])>{{ $s->title }}</button>
                @endforeach
            </span>
        @elseif ($season)
            <span class="ms-auto text-xs font-semibold text-ui-muted">{{ $season->title }}</span>
        @endif
    </div>

    {{-- Tabela ligi: punkty za typy i bonusy z rozegranych kolejek sezonu --}}
    <div class="mx-auto w-full max-w-4xl overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="border-b border-ui-line bg-ui-raised/60 text-[11px] font-bold uppercase tracking-wider text-ui-muted">
                    <tr>
                        <th class="w-12 py-2.5 ps-3 pe-1 text-start">#</th>
                        <th class="px-2 py-2.5 text-start">{{ __('Team') }}</th>
                        <th class="px-2 py-2.5 text-end" title="{{ __('Matchdays tipped') }}">{{ __('MD') }}</th>
                        <th class="hidden px-2 py-2.5 text-end sm:table-cell" title="{{ __('Exact scores') }}">{{ __('Exact') }}</th>
                        <th class="hidden px-2 py-2.5 text-end sm:table-cell" title="{{ __('Points in the last matchday') }}">{{ __('Last') }}</th>
                        <th class="py-2.5 pe-4 ps-2 text-end">{{ __('Pts') }}</th>
                        @if ($owner)<th class="w-10 pe-2"><span class="sr-only">{{ __('Remove') }}</span></th>@endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-ui-line/70">
                    @foreach ($this->table as $i => $row)
                        @php
                            $isMe = $row['user']->id === $me;
                            $medal = match ($i) {
                                0 => 'bg-gradient-to-br from-amber-300 to-amber-500 text-zinc-900 shadow-md shadow-amber-500/30',
                                1 => 'bg-gradient-to-br from-zinc-200 to-zinc-400 text-zinc-900 shadow-md shadow-zinc-500/20',
                                2 => 'bg-gradient-to-br from-orange-300 to-orange-500 text-orange-950 shadow-md shadow-orange-500/25',
                                default => null,
                            };
                            $medal = $row['points'] > 0 ? $medal : null;
                        @endphp
                        <tr wire:key="plt-{{ $row['user']->id }}" @class(['transition-colors', 'bg-amber-50 dark:bg-amber-500/10' => $isMe, 'hover:bg-ui-raised/60' => ! $isMe])>
                            <td @class(['w-12 py-2.5 ps-3 pe-1', 'shadow-[inset_4px_0_0_#f59e0b]' => $isMe])>
                                <span @class(['grid size-8 place-items-center rounded-full text-xs font-black tabular-nums', $medal => $medal, 'bg-ui-raised text-ui-muted ring-1 ring-ui-line' => ! $medal])>{{ $i + 1 }}</span>
                            </td>
                            <td class="max-w-52 px-2 py-2.5">
                                <a href="{{ route('team.show', $row['user']) }}" wire:navigate class="group flex min-w-0 items-center gap-2.5">
                                    <x-crest :team="$row['user']" :size="28" class="shrink-0" />
                                    <span class="min-w-0 truncate font-semibold group-hover:text-club group-hover:underline">{{ PrivateLeagues::teamName($row['user']) }}</span>
                                    @if ($isMe)<span class="shrink-0 rounded-full bg-amber-400 px-1.5 py-0.5 text-[11px] font-bold text-amber-950">{{ __('You') }}</span>@endif
                                    @if ($row['user']->id === $league->owner_id)<x-ui.icon name="star" variant="micro" class="shrink-0 text-amber-500" :title="__('Founder')" />@endif
                                </a>
                            </td>
                            <td class="px-2 py-2.5 text-end tabular-nums text-ui-muted">{{ $row['played'] }}</td>
                            <td class="hidden px-2 py-2.5 text-end tabular-nums text-ui-muted sm:table-cell">{{ $row['exact'] }}</td>
                            <td class="hidden px-2 py-2.5 text-end tabular-nums text-ui-muted sm:table-cell">{{ $row['last'] ?? '–' }}</td>
                            <td class="py-2.5 pe-4 ps-2 text-end"><span class="font-display text-lg font-black tabular-nums {{ $medal ? 'text-gold' : 'text-club' }}">{{ $row['points'] }}</span></td>
                            @if ($owner)
                                <td class="pe-2 text-end">
                                    @unless ($row['user']->id === $me)
                                        <x-ui.btn size="xs" variant="ghost" icon="user-minus" :aria-label="__('Remove')"
                                            x-on:click="$dispatch('confirm-action', { message: {{ \Illuminate\Support\Js::from(__('Remove :team from the league?', ['team' => PrivateLeagues::teamName($row['user'])])) }}, confirm: {{ \Illuminate\Support\Js::from(__('Remove')) }}, danger: true, run: () => $wire.remove({{ $row['user']->id }}) })" />
                                    @endunless
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    <p class="text-xs text-ui-muted">{{ __('Points for tips and matchday bonuses, the same as in the game, for the whole season, also from before joining. MD = matchdays tipped.') }}</p>

    {{-- Zaproszenie: link (kopiuj, udostępnij, WhatsApp) i kod do wpisania --}}
    <x-ui.card class="space-y-3"
        x-data="{ copied: false,
            copy() { navigator.clipboard?.writeText(@js($invite)).then(() => { this.copied = true; setTimeout(() => this.copied = false, 2000) }) },
            share() { if (navigator.share) { navigator.share({ title: @js($league->name), text: @js($shareText), url: @js($invite) }).catch(() => {}) } else { this.copy() } } }">
        <p class="font-display text-lg font-semibold uppercase">{{ __('Invite friends') }}</p>
        <p class="text-sm text-ui-muted">{{ __('Send the link. After signing up or logging in they join with one tap. Up to :count players.', ['count' => PrivateLeagues::MAX_MEMBERS]) }}</p>
        <div class="flex items-center gap-2">
            <input type="text" readonly value="{{ $invite }}" class="h-10 min-w-0 flex-1 rounded-xl border border-ui-line bg-ui-raised px-3 text-sm text-ui-muted" x-on:focus="$el.select()" />
            <x-ui.btn size="sm" icon="link" x-on:click="copy()"><span x-text="copied ? @js(__('Copied')) : @js(__('Copy'))"></span></x-ui.btn>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <x-ui.btn size="sm" variant="primary" icon="share" x-on:click="share()">{{ __('Share') }}</x-ui.btn>
            <x-ui.btn size="sm" :href="'https://wa.me/?text=' . rawurlencode($shareText . ' ' . $invite)" target="_blank" rel="noopener">WhatsApp</x-ui.btn>
            <span class="ms-auto text-sm text-ui-muted">{{ __('Code') }}: <span class="font-mono font-bold tracking-widest text-ui-ink">{{ $league->code }}</span></span>
        </div>
    </x-ui.card>

    @if ($owner)
        <x-ui.card class="space-y-3">
            <p class="font-display text-lg font-semibold uppercase">{{ __('Manage the league') }}</p>
            @if ($renaming)
                <form wire:submit="rename" class="flex flex-wrap items-start gap-2">
                    <x-ui.input wire:model="name" maxlength="{{ PrivateLeagues::NAME_MAX }}" class="min-w-0 flex-1" />
                    <x-ui.btn type="submit" variant="primary" icon="check">{{ __('Save') }}</x-ui.btn>
                    <x-ui.btn variant="ghost" wire:click="$set('renaming', false)">{{ __('Cancel') }}</x-ui.btn>
                </form>
            @endif
            <div class="flex flex-wrap gap-2">
                @unless ($renaming)
                    <x-ui.btn size="sm" icon="pencil-square" wire:click="$set('renaming', true)">{{ __('Change the name') }}</x-ui.btn>
                @endunless
                <x-ui.btn size="sm" icon="arrow-path"
                    x-on:click="$dispatch('confirm-action', { message: {{ \Illuminate\Support\Js::from(__('The current link and code will stop working. Members stay in the league.')) }}, confirm: {{ \Illuminate\Support\Js::from(__('New link')) }}, run: () => $wire.newInvite() })">{{ __('New invite link') }}</x-ui.btn>
                <x-ui.btn size="sm" variant="danger" icon="trash"
                    x-on:click="$dispatch('confirm-action', { message: {{ \Illuminate\Support\Js::from(__('The league and its table will be deleted for all members. Points in the game stay.')) }}, confirm: {{ \Illuminate\Support\Js::from(__('Delete the league')) }}, danger: true, run: () => $wire.deleteLeague() })">{{ __('Delete the league') }}</x-ui.btn>
            </div>
        </x-ui.card>
    @endif

    <div>
        <x-ui.btn size="sm" variant="ghost" icon="arrow-right-start-on-rectangle"
            x-on:click="$dispatch('confirm-action', { message: {{ \Illuminate\Support\Js::from($owner ? __('You are the founder. The league passes to the longest-standing member, or is deleted if you are alone.') : __('You can come back with the invite link.')) }}, confirm: {{ \Illuminate\Support\Js::from(__('Leave the league')) }}, danger: true, run: () => $wire.leave() })">{{ __('Leave the league') }}</x-ui.btn>
    </div>
</div>
