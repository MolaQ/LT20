<?php

use App\Models\Conversation;
use App\Models\User;
use App\Models\DirectMessage;
use App\Models\MessageReport;
use App\Support\DirectMessages;
use App\Support\Messages;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Wiadomości od graczy w panelu (App\Support\Messages, 02.12.2026, zamiast Biura skarg i wniosków): lista wątków
 * z filtrem (nieprzeczytane, otwarte, zamknięte, wszystkie) i szukaniem gracza, czat w wybranym wątku z odpowiedzią,
 * zamykaniem i otwieraniem. W odwołaniu od bana albo statusu Inactive przycisk zdejmuje rolę i zamyka wątek.
 * Admin może też sam napisać do gracza. Filtr „Zgłoszenia” pokazuje zgłoszone wiadomości między graczami
 * (App\Support\DirectMessages) z kontekstem rozmowy: admin odrzuca zgłoszenie albo usuwa wiadomość.
 */
new class extends Component {
    use WithPagination;

    #[Url(except: 'open')]
    public string $filter = 'open';

    #[Url(except: '')]
    public string $search = '';

    #[Url(as: 'watek', except: null)]
    public ?int $thread = null;

    public string $reply = '';

    public ?int $readId = null;

    // Nowa wiadomość do gracza
    public bool $composing = false;
    public string $playerSearch = '';
    public ?int $playerId = null;
    public string $subject = '';
    public string $body = '';

    public function mount(): void
    {
        if ($this->thread !== null) {
            $this->open($this->thread);
        }
    }

    public function render(): View
    {
        return $this->view()->title(__('Messages'));
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['filter', 'search'], true)) {
            $this->resetPage();
        }
        if ($property === 'playerSearch') {
            unset($this->players);
        }
    }

    #[Computed]
    public function stats(): array
    {
        return [
            'unread' => Messages::unreadForAdmin(),
            'open' => Conversation::whereNull('closed_at')->count(),
            'closed' => Conversation::whereNotNull('closed_at')->count(),
            'all' => Conversation::count(),
            'reports' => DirectMessages::openReports(),
        ];
    }

    /** Zgłoszone wiadomości graczy czekające na decyzję, z kilkoma wcześniejszymi wiadomościami rozmowy. */
    #[Computed]
    public function reports()
    {
        $messages = DirectMessage::with(['author:id,name,team_name', 'thread.userA:id,name,team_name', 'thread.userB:id,name,team_name',
            'reports' => fn ($q) => $q->whereNull('resolved_at')->with('reporter:id,name,team_name')])
            ->whereHas('reports', fn ($q) => $q->whereNull('resolved_at'))
            ->orderBy('id')
            ->get();

        foreach ($messages as $message) {
            $message->setRelation('context', DirectMessage::with('author:id,name,team_name')
                ->where('direct_thread_id', $message->direct_thread_id)->where('id', '<', $message->id)
                ->latest('id')->limit(3)->get()->reverse()->values());
        }

        return $messages;
    }

    /** Decyzja w zgłoszeniu: usunięcie wiadomości albo odrzucenie zgłoszenia. */
    public function resolveReport(int $messageId, bool $remove): void
    {
        $report = MessageReport::where('direct_message_id', $messageId)->whereNull('resolved_at')->first();
        if ($report) {
            DirectMessages::resolve($report, $remove);
            $this->dispatch('ui-toast', variant: 'success', text: $remove ? __('Message removed.') : __('Report dismissed.'));
        }
        unset($this->reports, $this->stats);
    }

    #[Computed]
    public function conversations()
    {
        $needle = trim($this->search);

        return Conversation::with('user:id,name,team_name')
            ->withExists(['messages as unread' => fn ($q) => $q->where('from_admin', false)
                ->where(fn ($w) => $w->whereNull('conversations.admin_read_id')->orWhereColumn('conversation_messages.id', '>', 'conversations.admin_read_id'))])
            ->when($this->filter === 'unread', fn ($q) => $q->unreadByAdmin())
            ->when($this->filter === 'open', fn ($q) => $q->whereNull('closed_at'))
            ->when($this->filter === 'closed', fn ($q) => $q->whereNotNull('closed_at'))
            ->when($needle !== '', fn ($q) => $q->where(fn ($w) => $w->where('subject', 'like', '%' . $needle . '%')
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', '%' . $needle . '%')->orWhere('team_name', 'like', '%' . $needle . '%')->orWhere('email', 'like', '%' . $needle . '%'))))
            ->orderByDesc('last_message_at')->orderByDesc('id')
            ->paginate(20);
    }

    #[Computed]
    public function current(): ?Conversation
    {
        return $this->thread ? Conversation::with(['messages.author:id,name', 'user:id,name,email,team_name', 'user.roles:id,name'])->find($this->thread) : null;
    }

    /** Gracze do nowej wiadomości (od 2 liter: nazwa, zespół albo e-mail). */
    #[Computed]
    public function players()
    {
        $needle = trim($this->playerSearch);

        return mb_strlen($needle) < 2 ? collect() : User::where(fn ($q) => $q->where('name', 'like', '%' . $needle . '%')
            ->orWhere('team_name', 'like', '%' . $needle . '%')->orWhere('email', 'like', '%' . $needle . '%'))
            ->orderBy('name')->limit(8)->get(['id', 'name', 'team_name']);
    }

    public function open(int $id): void
    {
        $conversation = Conversation::find($id);
        if (! $conversation) {
            $this->thread = null;

            return;
        }

        $this->thread = $conversation->id;
        $this->composing = false;
        $this->readId = $conversation->admin_read_id;
        $this->reset('reply');
        $this->resetValidation();
        Messages::markRead($conversation, admin: true);
        unset($this->current, $this->conversations, $this->stats);
    }

    public function back(): void
    {
        $this->thread = null;
        $this->composing = false;
    }

    public function compose(?int $userId = null): void
    {
        $this->composing = true;
        $this->thread = null;
        $this->playerId = $userId;
        $this->reset('playerSearch', 'subject', 'body');
        $this->resetValidation();
    }

    public function pickPlayer(int $id): void
    {
        $this->playerId = User::whereKey($id)->value('id');
        $this->playerSearch = '';
    }

    public function start(): void
    {
        $this->validate([
            'playerId' => ['required', 'integer', 'exists:users,id'],
            'subject' => ['required', 'string', 'max:' . Messages::SUBJECT_MAX],
            'body' => ['required', 'string', 'max:' . Messages::BODY_MAX],
        ], [], ['playerId' => __('Player'), 'subject' => __('Subject'), 'body' => __('Message')]);

        $conversation = Messages::startByAdmin(auth()->user(), User::findOrFail($this->playerId), $this->subject, $this->body);
        $this->open($conversation->id);
        $this->dispatch('ui-toast', variant: 'success', text: __('Message sent.'));
    }

    public function send(): void
    {
        $conversation = $this->current;
        abort_unless($conversation, 404);

        $this->reply = trim($this->reply);
        $this->validate(['reply' => ['required', 'string', 'max:' . Messages::BODY_MAX]], [], ['reply' => __('Message')]);

        Messages::send($conversation, auth()->user(), $this->reply, fromAdmin: true);
        $this->reset('reply');
        $this->readId = null;
        unset($this->current, $this->conversations, $this->stats);
    }

    public function toggleClosed(): void
    {
        $conversation = $this->current;
        abort_unless($conversation, 404);

        Messages::close($conversation, ! $conversation->isClosed());
        unset($this->current, $this->conversations, $this->stats);
        $this->dispatch('ui-toast', text: $conversation->fresh()?->isClosed() ? __('Conversation closed.') : __('Conversation reopened.'));
    }

    public function acceptAppeal(): void
    {
        $conversation = $this->current;
        abort_unless($conversation, 404);

        try {
            Messages::acceptAppeal($conversation, auth()->user());
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());

            return;
        }

        unset($this->current, $this->conversations, $this->stats);
        $this->dispatch('ui-toast', variant: 'success', text: __('Appeal accepted. The player was told.'));
    }

    public function refreshThread(): void
    {
        if ($this->current && $this->current->messages->last()?->id !== $this->current->admin_read_id) {
            Messages::markRead($this->current, admin: true);
        }
        unset($this->current, $this->conversations, $this->stats);
    }
}; ?>

@php
    $current = $this->current;
    $detail = $current !== null || $composing;
    $appealRole = $current ? match ($current->topic) {
        \App\Models\Conversation::BAN_APPEAL => \App\Enums\RoleName::Banned->value,
        \App\Models\Conversation::INACTIVE_APPEAL => \App\Enums\RoleName::Inactive->value,
        default => null,
    } : null;
    $canAccept = $appealRole && $current->user?->hasRole($appealRole);
    $picked = $playerId ? \App\Models\User::find($playerId, ['id', 'name', 'team_name']) : null;
@endphp

<div class="space-y-6">
    <x-admin-hero :title="__('Messages')" icon="envelope"
        :subtitle="__('Questions, problems and appeals from the players. Your reply reaches the player at once, also as a notification.')">
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            @foreach (['unread' => [__('Unread'), 'warn'], 'open' => [__('Open'), null], 'closed' => [__('Closed'), 'good'], 'reports' => [__('Reports'), 'warn']] as $key => [$label, $tone])
                <button type="button" wire:click="$set('filter', '{{ $key }}')" class="text-start">
                    <x-admin-hero-stat :label="$label" :value="$this->stats[$key]" :tone="$this->stats[$key] > 0 ? $tone : null"
                        :class="'h-full transition hover:bg-white/[0.12]' . ($filter === $key ? ' ring-2! ring-(--club-accent)!' : '')" />
                </button>
            @endforeach
        </div>
    </x-admin-hero>

    @if ($filter === 'reports')
        {{-- Zgłoszone wiadomości między graczami --}}
        <div class="space-y-4">
            <x-ui.filter-pills model="filter" :value="$filter" :counts="$this->stats"
                :options="['unread' => __('Unread'), 'open' => __('Open'), 'closed' => __('Closed'), 'all' => __('All'), 'reports' => __('Reports')]" />

            @forelse ($this->reports as $message)
                @php
                    $thread = $message->thread;
                @endphp
                <x-ui.card wire:key="report-{{ $message->id }}" class="space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <span class="font-semibold">{{ $thread?->userA?->team_name ?: $thread?->userA?->name }} ↔ {{ $thread?->userB?->team_name ?: $thread?->userB?->name }}</span>
                        <x-ui.badge size="sm" color="red">{{ trans_choice(':count report|:count reports', $message->reports->count(), ['count' => $message->reports->count()]) }}</x-ui.badge>
                    </div>

                    <ol class="space-y-1.5 text-sm">
                        @foreach ($message->context as $earlier)
                            <li class="text-ui-muted" wire:key="ctx-{{ $earlier->id }}">
                                <span class="font-semibold">{{ $earlier->author?->team_name ?: $earlier->author?->name }}:</span>
                                {{ $earlier->removed_at ? __('Message removed by the administrator') : $earlier->body }}
                            </li>
                        @endforeach
                        <li class="rounded-xl border border-bad/40 bg-bad/10 px-3 py-2">
                            <span class="font-semibold">{{ $message->author?->team_name ?: $message->author?->name }}:</span>
                            <span class="whitespace-pre-line break-words">{{ $message->body }}</span>
                            <span class="block text-[11px] text-ui-muted">{{ $message->created_at?->format('d.m.Y H:i') }}</span>
                        </li>
                    </ol>

                    <ul class="space-y-1 text-xs text-ui-muted">
                        @foreach ($message->reports as $report)
                            <li wire:key="rep-{{ $report->id }}">
                                {{ __('Reported by :team', ['team' => $report->reporter?->team_name ?: $report->reporter?->name]) }}@if ($report->reason): „{{ $report->reason }}”@endif
                            </li>
                        @endforeach
                    </ul>

                    <div class="flex flex-wrap gap-2">
                        <x-ui.btn size="sm" variant="danger" icon="trash" wire:click="resolveReport({{ $message->id }}, true)"
                            wire:confirm="{{ __('Remove this message? Both players will see that the administrator removed it.') }}">{{ __('Remove message') }}</x-ui.btn>
                        <x-ui.btn size="sm" variant="ghost" icon="x-mark" wire:click="resolveReport({{ $message->id }}, false)">{{ __('Dismiss report') }}</x-ui.btn>
                        @if ($message->author)
                            <x-ui.btn size="sm" variant="ghost" icon="user" :href="route('dashboard.users', ['search' => $message->author->name])" wire:navigate>{{ __('Author in users') }}</x-ui.btn>
                        @endif
                    </div>
                </x-ui.card>
            @empty
                <p class="rounded-2xl border border-dashed border-ui-line px-4 py-10 text-center text-sm text-ui-muted">{{ __('No reported messages.') }}</p>
            @endforelse
        </div>
    @else
    <div class="grid grid-cols-[minmax(0,1fr)] gap-4 xl:grid-cols-[24rem_minmax(0,1fr)]">
        <aside @class(['h-fit space-y-3', 'hidden xl:block' => $detail])>
            <div class="space-y-2 rounded-2xl border border-ui-line bg-ui-surface p-3">
                <x-ui.filter-pills model="filter" :value="$filter" :counts="$this->stats"
                    :options="['unread' => __('Unread'), 'open' => __('Open'), 'closed' => __('Closed'), 'all' => __('All'), 'reports' => __('Reports')]" />
                <x-ui.input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Player or subject')" />
            </div>
            <x-ui.btn icon="pencil-square" class="w-full" wire:click="compose">{{ __('Write to a player') }}</x-ui.btn>

            <nav class="divide-y divide-ui-line overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm">
                @forelse ($this->conversations as $conversation)
                    <button type="button" wire:click="open({{ $conversation->id }})" wire:key="admin-conv-{{ $conversation->id }}"
                        @class([
                            'flex w-full items-start gap-3 px-4 py-3 text-start transition',
                            'bg-club/10 shadow-[inset_3px_0_0_var(--color-club)]' => $current?->id === $conversation->id,
                            'hover:bg-ui-raised' => $current?->id !== $conversation->id,
                        ])>
                        <span @class(['mt-1.5 size-2 shrink-0 rounded-full', 'bg-club' => $conversation->unread, 'bg-transparent' => ! $conversation->unread])></span>
                        <span class="min-w-0 flex-1">
                            <span class="flex items-center justify-between gap-2">
                                <span @class(['truncate text-sm', 'font-black' => $conversation->unread, 'font-semibold' => ! $conversation->unread])>{{ $conversation->user?->team_name ?: $conversation->user?->name }}</span>
                                <span class="shrink-0 text-[11px] text-ui-muted">{{ $conversation->last_message_at?->diffForHumans(short: true) }}</span>
                            </span>
                            <span class="block truncate text-xs text-ui-muted">{{ $conversation->subject }}</span>
                        </span>
                        @if ($conversation->topic !== \App\Models\Conversation::OTHER)
                            <x-ui.badge size="sm" color="amber">{{ __('Appeal') }}</x-ui.badge>
                        @endif
                    </button>
                @empty
                    <p class="px-4 py-6 text-center text-sm text-ui-muted">{{ __('Nothing here.') }}</p>
                @endforelse
            </nav>
            <x-ui.pagination :paginator="$this->conversations" />
        </aside>

        <section @class(['min-w-0', 'hidden xl:block' => ! $detail])>
            @if ($composing)
                <x-ui.card class="space-y-4">
                    <div class="flex items-center gap-2">
                        <x-ui.btn size="sm" variant="ghost" icon="arrow-left" wire:click="back" class="xl:hidden" />
                        <x-ui.heading size="lg">{{ __('Write to a player') }}</x-ui.heading>
                    </div>
                    <form wire:submit="start" class="space-y-4">
                        @if ($picked)
                            <div class="flex items-center justify-between gap-2 rounded-xl border border-ui-line bg-ui-raised px-3 py-2 text-sm">
                                <span><span class="font-semibold">{{ $picked->team_name ?: $picked->name }}</span> <span class="text-ui-muted">· {{ $picked->name }}</span></span>
                                <x-ui.btn size="xs" variant="ghost" icon="x-mark" wire:click="$set('playerId', null)" />
                            </div>
                        @else
                            <x-ui.input wire:model.live.debounce.300ms="playerSearch" icon="magnifying-glass" :label="__('Player')" :placeholder="__('Name, team or e-mail (min. 2 letters)')" />
                            @if ($this->players->isNotEmpty())
                                <div class="divide-y divide-ui-line overflow-hidden rounded-xl border border-ui-line">
                                    @foreach ($this->players as $player)
                                        <button type="button" wire:click="pickPlayer({{ $player->id }})" wire:key="pick-{{ $player->id }}" class="flex w-full justify-between gap-2 px-3 py-1.5 text-start text-sm hover:bg-ui-raised">
                                            <span class="font-semibold">{{ $player->team_name ?: $player->name }}</span><span class="text-ui-muted">{{ $player->name }}</span>
                                        </button>
                                    @endforeach
                                </div>
                            @endif
                        @endif
                        <x-ui.error name="playerId" />
                        <x-ui.input wire:model="subject" :label="__('Subject')" maxlength="{{ \App\Support\Messages::SUBJECT_MAX }}" />
                        <x-ui.textarea wire:model="body" :label="__('Message')" rows="5" maxlength="{{ \App\Support\Messages::BODY_MAX }}" />
                        <x-ui.btn type="submit" variant="primary" icon="paper-airplane">{{ __('Send') }}</x-ui.btn>
                    </form>
                </x-ui.card>
            @elseif ($current)
                <div class="flex flex-col overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm" wire:poll.30s="refreshThread">
                    <header class="flex flex-wrap items-center gap-2 border-b border-ui-line px-4 py-3">
                        <x-ui.btn size="sm" variant="ghost" icon="arrow-left" wire:click="back" class="xl:hidden" />
                        <div class="min-w-0 flex-1">
                            <h2 class="truncate font-bold">{{ $current->subject }}</h2>
                            <p class="truncate text-xs text-ui-muted">
                                {{ $current->topicLabel() }} ·
                                @if ($current->user)
                                    <x-ui.link :href="route('dashboard.users', ['search' => $current->user->email])" wire:navigate>{{ $current->user->team_name ?: $current->user->name }}</x-ui.link>
                                    · {{ $current->user->roles->pluck('name')->join(', ') ?: __('no role') }}
                                @endif
                            </p>
                        </div>
                        @if ($canAccept)
                            <x-ui.btn size="sm" variant="primary" icon="check" wire:click="acceptAppeal"
                                wire:confirm="{{ $appealRole === \App\Enums\RoleName::Banned->value ? __('The ban will be lifted and the player returns to the game.') : __('The Inactive status will be lifted and the player returns to Liga podwórkowa.') }}">
                                {{ $appealRole === \App\Enums\RoleName::Banned->value ? __('Lift the ban') : __('Restore the player') }}
                            </x-ui.btn>
                        @endif
                        <x-ui.btn size="sm" variant="ghost" :icon="$current->isClosed() ? 'lock-open' : 'lock-closed'" wire:click="toggleClosed">
                            {{ $current->isClosed() ? __('Reopen') : __('Close') }}
                        </x-ui.btn>
                    </header>

                    <div class="max-h-[60vh] min-h-48 overflow-y-auto bg-ui-raised/40 px-3 py-4 sm:px-5"
                        x-data x-init="$el.scrollTop = $el.scrollHeight; new MutationObserver(() => $el.scrollTop = $el.scrollHeight).observe($el, { childList: true, subtree: true })">
                        @include('partials.conversation-thread', ['conversation' => $current, 'asAdmin' => true, 'readId' => $readId])
                    </div>

                    <form wire:submit="send" class="flex items-end gap-2 border-t border-ui-line p-3">
                        <textarea wire:model="reply" rows="2" maxlength="{{ \App\Support\Messages::BODY_MAX }}" placeholder="{{ $current->isClosed() ? __('A reply reopens the conversation…') : __('Write a reply…') }}"
                            x-on:keydown.ctrl.enter.prevent="$wire.send()" x-on:keydown.meta.enter.prevent="$wire.send()"
                            class="min-h-11 flex-1 resize-y rounded-xl border border-ui-line bg-ui-surface px-3 py-2 text-base text-ui-ink placeholder:text-ui-muted focus:border-club focus:outline-none focus:ring-2 focus:ring-club/30"></textarea>
                        <x-ui.btn type="submit" variant="primary" icon="paper-airplane" :aria-label="__('Send')" class="h-11 shrink-0" />
                    </form>
                    <x-ui.error name="reply" class="px-4 pb-3" />
                </div>
            @else
                <div class="grid min-h-64 place-items-center rounded-2xl border border-dashed border-ui-line px-4 py-10 text-center">
                    <div class="space-y-2">
                        <x-ui.icon name="envelope" class="mx-auto size-10 text-ui-muted" />
                        <p class="text-sm text-ui-muted">{{ __('Pick a conversation on the left.') }}</p>
                    </div>
                </div>
            @endif
        </section>
    </div>
    @endif
</div>
