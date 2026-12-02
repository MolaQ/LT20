<?php

use App\Models\DirectMessage;
use App\Models\DirectThread;
use App\Models\User;
use App\Support\DirectMessages;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Zakładka „Gracze” na stronie Wiadomości (App\Support\DirectMessages, 02.12.2026): lista rozmów z innymi graczami,
 * czat, blokowanie i zgłaszanie wiadomości. Nową rozmowę zaczyna przycisk „Napisz” na profilu drużyny (?gracz=id).
 * Na telefonie lista albo rozmowa, na komputerze obok siebie (jak rozmowy z administratorem).
 */
new class extends Component {
    #[Url(as: 'rozmowa', except: null)]
    public ?int $threadId = null;

    /** Nowa rozmowa z graczem z profilu drużyny. */
    #[Url(as: 'gracz', except: null)]
    public ?int $to = null;

    public string $reply = '';

    public ?int $readId = null;

    /** Zgłaszana wiadomość (okno z powodem). */
    public ?int $reportId = null;

    public string $reason = '';

    public function mount(): void
    {
        $me = auth()->id();

        if ($this->to !== null) {
            // Istniejąca rozmowa z tym graczem otwiera się od razu, nowa czeka na pierwszą wiadomość.
            if ($this->to === $me || ! User::whereKey($this->to)->exists()) {
                $this->to = null;
            } elseif ($thread = DirectMessages::find($me, $this->to)) {
                $this->open($thread->id);
            }
        } elseif ($this->threadId !== null) {
            $this->open($this->threadId);
        }
    }

    #[Computed]
    public function threads()
    {
        $me = auth()->id();

        return DirectThread::for($me)->with(['userA:id,name,team_name', 'userB:id,name,team_name'])
            ->addSelect(['unread' => DirectMessage::selectRaw('count(*)')
                ->whereColumn('direct_thread_id', 'direct_threads.id')
                ->where('author_id', '!=', $me)
                ->whereRaw('direct_messages.id > coalesce(case when direct_threads.user_a_id = ? then direct_threads.a_read_id else direct_threads.b_read_id end, 0)', [$me])])
            ->addSelect(['last_body' => DirectMessage::select('body')->whereColumn('direct_thread_id', 'direct_threads.id')->whereNull('removed_at')->latest('id')->limit(1)])
            ->orderByDesc('last_message_at')
            ->get();
    }

    #[Computed]
    public function current(): ?DirectThread
    {
        return $this->threadId ? DirectThread::for(auth()->id())->with(['messages', 'userA:id,name,team_name', 'userB:id,name,team_name'])->find($this->threadId) : null;
    }

    /** Rozmówca: z otwartej rozmowy albo nowy z profilu. */
    #[Computed]
    public function partner(): ?User
    {
        if ($this->current) {
            return $this->current->other(auth()->id());
        }

        return $this->to ? User::find($this->to, ['id', 'name', 'team_name']) : null;
    }

    public function open(int $id): void
    {
        $thread = DirectThread::for(auth()->id())->find($id);
        if (! $thread) {
            $this->threadId = null;

            return;
        }

        $this->threadId = $thread->id;
        $this->to = null;
        $this->readId = $thread->readIdFor(auth()->id());
        $this->reset('reply', 'reportId', 'reason');
        $this->resetValidation();
        DirectMessages::markRead($thread, auth()->id());
        unset($this->current, $this->threads, $this->partner);
        $this->dispatch('messages-read');
    }

    public function back(): void
    {
        $this->threadId = null;
        $this->to = null;
    }

    public function send(): void
    {
        $partner = $this->partner;
        abort_unless($partner, 404);

        $this->validate(['reply' => ['required', 'string', 'max:' . DirectMessages::BODY_MAX]], [], ['reply' => __('Message')]);

        try {
            $message = DirectMessages::send(auth()->user(), $partner, $this->reply);
        } catch (DomainException $e) {
            $this->addError('reply', $e->getMessage());

            return;
        }

        $this->reset('reply');
        $this->threadId = $message->direct_thread_id;
        $this->to = null;
        $this->readId = null;
        unset($this->current, $this->threads, $this->partner);
    }

    public function toggleBlock(): void
    {
        $partner = $this->partner;
        abort_unless($partner, 404);

        if (DirectMessages::hasBlocked(auth()->id(), $partner->id)) {
            DirectMessages::unblock(auth()->user(), $partner->id);
            $this->dispatch('ui-toast', text: __('Player unblocked.'));
        } else {
            DirectMessages::block(auth()->user(), $partner->id);
            $this->dispatch('ui-toast', text: __('Player blocked: neither of you can write until you unblock.'));
        }
    }

    public function askReport(int $id): void
    {
        $this->reportId = $id;
        $this->reason = '';
        $this->dispatch('ui-sheet', name: 'report-message');
    }

    public function report(): void
    {
        $message = DirectMessage::find($this->reportId);
        abort_unless($message, 404);
        $this->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            DirectMessages::report($message, auth()->user(), $this->reason);
        } catch (DomainException $e) {
            $this->dispatch('ui-toast', variant: 'danger', text: $e->getMessage());

            return;
        }

        $this->reset('reportId', 'reason');
        $this->dispatch('ui-sheet', name: 'report-message', open: false);
        $this->dispatch('ui-toast', variant: 'success', text: __('Reported. The administrator will look at it.'));
    }

    public function refreshThread(): void
    {
        $thread = $this->current;
        if ($thread && $thread->messages->last()?->id !== $thread->readIdFor(auth()->id())) {
            DirectMessages::markRead($thread, auth()->id());
            $this->dispatch('messages-read');
        }
        unset($this->current, $this->threads);
    }
}; ?>

@php
    $me = auth()->id();
    $current = $this->current;
    $partner = $this->partner;
    $detail = $partner !== null;
    $blockedByMe = $partner ? \App\Support\DirectMessages::hasBlocked($me, $partner->id) : false;
    $blocked = $partner ? \App\Support\DirectMessages::blocked($me, $partner->id) : false;
    $canWrite = \App\Support\DirectMessages::canWrite(auth()->user());
@endphp

<div class="grid grid-cols-[minmax(0,1fr)] gap-4 lg:grid-cols-[20rem_minmax(0,1fr)] lg:gap-6">
    <aside @class(['h-fit space-y-3', 'hidden lg:block' => $detail])>
        @if ($this->threads->isNotEmpty())
            <nav class="divide-y divide-ui-line overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm" aria-label="{{ __('Conversations') }}">
                @foreach ($this->threads as $thread)
                    @php
                        $other = $thread->other($me);
                    @endphp
                    <button type="button" wire:click="open({{ $thread->id }})" wire:key="dm-{{ $thread->id }}"
                        @class([
                            'flex w-full items-start gap-3 px-4 py-3 text-start transition',
                            'bg-club/10 shadow-[inset_3px_0_0_var(--color-club)]' => $current?->id === $thread->id,
                            'hover:bg-ui-raised' => $current?->id !== $thread->id,
                        ])>
                        <span class="grid size-9 shrink-0 place-items-center rounded-full bg-club/15 text-xs font-black text-club">{{ mb_strtoupper(mb_substr($other?->team_name ?: $other?->name ?? '?', 0, 2)) }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="flex items-center justify-between gap-2">
                                <span @class(['truncate text-sm', 'font-black' => $thread->unread > 0, 'font-semibold' => $thread->unread == 0])>{{ $other?->team_name ?: $other?->name }}</span>
                                <span class="shrink-0 text-[11px] text-ui-muted">{{ $thread->last_message_at?->diffForHumans(short: true) }}</span>
                            </span>
                            <span class="block truncate text-xs text-ui-muted">{{ $thread->last_body ?? __('Message removed') }}</span>
                        </span>
                        @if ($thread->unread > 0)
                            <span class="mt-1 grid min-w-5 place-items-center rounded-full bg-club px-1 text-[10px] font-bold text-club-ink">{{ $thread->unread }}</span>
                        @endif
                    </button>
                @endforeach
            </nav>
        @else
            <div class="space-y-2 rounded-2xl border border-dashed border-ui-line px-4 py-6 text-center text-sm text-ui-muted">
                <x-ui.icon name="users" class="mx-auto size-8" />
                <p>{{ __('No conversations with players yet. Open a team profile and press “Write”.') }}</p>
            </div>
        @endif
    </aside>

    <section @class(['min-w-0', 'hidden lg:block' => ! $detail])>
        @if ($partner)
            <div class="flex flex-col overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm" @if ($current) wire:poll.20s="refreshThread" @endif>
                <header class="flex items-center gap-2 border-b border-ui-line px-4 py-3">
                    <button type="button" wire:click="back" class="grid size-8 shrink-0 place-items-center rounded-full text-ui-muted hover:bg-ui-raised lg:hidden" aria-label="{{ __('Back') }}">
                        <x-ui.icon name="arrow-left" variant="mini" />
                    </button>
                    <a href="{{ route('team.show', $partner) }}" wire:navigate class="min-w-0 flex-1 truncate font-bold hover:text-club hover:underline">{{ $partner->team_name ?: $partner->name }}</a>
                    @if ($blockedByMe)
                        <x-ui.btn size="sm" variant="ghost" icon="lock-open" wire:click="toggleBlock">{{ __('Unblock') }}</x-ui.btn>
                    @else
                        <x-ui.btn size="sm" variant="ghost" icon="no-symbol" wire:click="toggleBlock"
                            wire:confirm="{{ __('Block this player? Neither of you will be able to write until you unblock.') }}">{{ __('Block') }}</x-ui.btn>
                    @endif
                </header>

                <div class="max-h-[60vh] min-h-48 overflow-y-auto bg-ui-raised/40 px-3 py-4 sm:px-5"
                    x-data x-init="$el.scrollTop = $el.scrollHeight; new MutationObserver(() => $el.scrollTop = $el.scrollHeight).observe($el, { childList: true, subtree: true })">
                    @if ($current)
                        @php
                            $newShown = false;
                        @endphp
                        <ol class="flex flex-col gap-3" aria-live="polite">
                            @foreach ($current->messages as $message)
                                @php
                                    $mine = $message->author_id === $me;
                                    $isNew = ! $mine && ! $newShown && $readId !== null && $message->id > $readId;
                                    $newShown = $newShown || $isNew;
                                @endphp
                                @if ($isNew)
                                    <li class="flex items-center gap-2 text-[11px] font-bold uppercase tracking-wider text-club" wire:key="dm-new-{{ $message->id }}">
                                        <span class="h-px flex-1 bg-club/40"></span>{{ __('New') }}<span class="h-px flex-1 bg-club/40"></span>
                                    </li>
                                @endif
                                <li wire:key="dm-msg-{{ $message->id }}" @class(['group flex max-w-[85%] flex-col gap-1 sm:max-w-[75%]', 'self-end items-end' => $mine, 'self-start items-start' => ! $mine])>
                                    <span class="flex items-center gap-1.5 px-1 text-[11px] text-ui-muted">
                                        <time datetime="{{ $message->created_at?->toIso8601String() }}" title="{{ $message->created_at?->format('d.m.Y H:i') }}">{{ $message->created_at?->diffForHumans() }}</time>
                                        @if (! $mine && ! $message->removed_at)
                                            <button type="button" wire:click="askReport({{ $message->id }})" class="text-ui-muted opacity-60 transition hover:text-bad hover:opacity-100" title="{{ __('Report') }}" aria-label="{{ __('Report') }}">
                                                <x-ui.icon name="flag" variant="micro" class="size-3.5" />
                                            </button>
                                        @endif
                                    </span>
                                    @if ($message->removed_at)
                                        <div class="rounded-2xl border border-dashed border-ui-line px-3.5 py-2 text-xs italic text-ui-muted">{{ __('Message removed by the administrator') }}</div>
                                    @else
                                        <div @class([
                                            'whitespace-pre-line break-words rounded-2xl px-3.5 py-2.5 text-sm shadow-sm',
                                            'rounded-br-md bg-club text-club-ink' => $mine,
                                            'rounded-bl-md border border-ui-line bg-ui-surface text-ui-ink' => ! $mine,
                                        ])>{{ $message->body }}</div>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                    @else
                        <p class="py-10 text-center text-sm text-ui-muted">{{ __('Say hello to :team.', ['team' => $partner->team_name ?: $partner->name]) }}</p>
                    @endif
                </div>

                @if (! $canWrite)
                    <p class="border-t border-ui-line px-4 py-3 text-sm text-ui-muted">{{ __('Confirm your e-mail address to write to other players.') }}</p>
                @elseif ($blocked)
                    <p class="border-t border-ui-line px-4 py-3 text-sm text-ui-muted">{{ $blockedByMe ? __('You blocked this player. Unblock to write again.') : __('You cannot write to this player.') }}</p>
                @else
                    <form wire:submit="send" class="flex items-end gap-2 border-t border-ui-line p-3">
                        <textarea wire:model="reply" rows="2" maxlength="{{ \App\Support\DirectMessages::BODY_MAX }}" placeholder="{{ __('Write a message…') }}"
                            x-on:keydown.ctrl.enter.prevent="$wire.send()" x-on:keydown.meta.enter.prevent="$wire.send()"
                            class="min-h-11 flex-1 resize-y rounded-xl border border-ui-line bg-ui-surface px-3 py-2 text-base text-ui-ink placeholder:text-ui-muted focus:border-club focus:outline-none focus:ring-2 focus:ring-club/30"></textarea>
                        <x-ui.btn type="submit" variant="primary" icon="paper-airplane" :aria-label="__('Send')" class="h-11 shrink-0" />
                    </form>
                    <x-ui.error name="reply" class="px-4 pb-3" />
                @endif
            </div>
        @else
            <div class="grid min-h-64 place-items-center rounded-2xl border border-dashed border-ui-line px-4 py-10 text-center">
                <div class="space-y-2">
                    <x-ui.icon name="users" class="mx-auto size-10 text-ui-muted" />
                    <p class="text-sm text-ui-muted">{{ __('Pick a conversation or open a team profile and press “Write”.') }}</p>
                </div>
            </div>
        @endif
    </section>

    <x-ui.modal name="report-message" class="md:w-[28rem]">
        <form wire:submit="report" class="space-y-4">
            <x-ui.heading size="lg">{{ __('Report the message') }}</x-ui.heading>
            <x-ui.text class="text-sm">{{ __('The administrator will see the message and can remove it or ban the author.') }}</x-ui.text>
            <x-ui.textarea wire:model="reason" :label="__('Reason (optional)')" rows="3" maxlength="300" />
            <div class="flex justify-end gap-2">
                <x-ui.modal.close><x-ui.btn variant="ghost">{{ __('Cancel') }}</x-ui.btn></x-ui.modal.close>
                <x-ui.btn type="submit" variant="danger" icon="flag">{{ __('Report') }}</x-ui.btn>
            </div>
        </form>
    </x-ui.modal>
</div>
