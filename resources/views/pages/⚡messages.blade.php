<?php

use App\Models\Conversation;
use App\Support\Messages;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Wiadomości do administratora (App\Support\Messages, 02.12.2026, zamiast Biura skarg i wniosków): lista wątków gracza
 * z kropką przy nieprzeczytanej odpowiedzi, czat w wybranym wątku i formularz nowej wiadomości z tematem
 * (odwołania od bana i statusu Inactive tylko dla kont z tą rolą). Na telefonie lista albo wątek, na komputerze obok siebie.
 */
new #[Layout('layouts::public')] class extends Component {
    #[Url(as: 'watek', except: null)]
    public ?int $thread = null;

    /** Skrzynka: rozmowy z administratorem albo z graczami (zakładka „Gracze”, App\Support\DirectMessages). */
    #[Url(as: 'skrzynka', except: 'admin')]
    public string $box = 'admin';

    /** Formularz nowej wiadomości zamiast wątku. */
    public bool $composing = false;

    public string $topic = Conversation::OTHER;

    public string $subject = '';

    public string $body = '';

    public string $reply = '';

    /** Kiedy gracz czytał otwarty wątek przed jego otwarciem (kreska „Nowe”). */
    public ?int $readId = null;

    public function mount(): void
    {
        if (! in_array($this->box, ['admin', 'gracze'], true)) {
            $this->box = 'admin';
        }

        if ($this->box === 'gracze') {
            // Zakładka graczy: rozmowy z administratorem czekają, formularz nie otwiera się sam.
        } elseif ($this->thread !== null) {
            $this->open($this->thread);
        } elseif (! auth()->user()->conversations()->exists()) {
            $this->composing = true;
        }
        $this->topic = array_key_first($this->topics) ?? Conversation::OTHER;
    }

    public function render(): View
    {
        return $this->view()->title(__('Messages'));
    }

    /** @return array<string, string> */
    #[Computed]
    public function topics(): array
    {
        return Messages::topics(auth()->user());
    }

    public function switchBox(string $box): void
    {
        $this->box = $box === 'gracze' ? 'gracze' : 'admin';
        $this->thread = null;
        $this->composing = false;
    }

    /** Licznik nieprzeczytanych na zakładce „Gracze”. */
    #[Computed]
    public function unreadPlayers(): int
    {
        return \App\Support\DirectMessages::unreadFor(auth()->user());
    }

    /** Czat graczy oznaczył rozmowę jako przeczytaną: licznik na zakładce od nowa. */
    #[On('messages-read')]
    public function refreshCounts(): void
    {
        unset($this->unreadPlayers);
    }

    #[Computed]
    public function conversations()
    {
        return Conversation::where('user_id', auth()->id())
            ->withExists(['messages as unread' => fn ($q) => $q->where('from_admin', true)
                ->where(fn ($w) => $w->whereNull('conversations.user_read_id')->orWhereColumn('conversation_messages.id', '>', 'conversations.user_read_id'))])
            ->withCount('messages')
            ->orderByDesc('last_message_at')->orderByDesc('id')
            ->get();
    }

    #[Computed]
    public function current(): ?Conversation
    {
        return $this->thread ? Conversation::with(['messages.author:id,name', 'user:id,name,team_name'])->where('user_id', auth()->id())->find($this->thread) : null;
    }

    public function open(int $id): void
    {
        $conversation = Conversation::where('user_id', auth()->id())->find($id);
        if (! $conversation) {
            $this->thread = null;

            return;
        }

        $this->thread = $conversation->id;
        $this->composing = false;
        $this->readId = $conversation->user_read_id;
        $this->reset('reply');
        $this->resetValidation();
        Messages::markRead($conversation, admin: false);
        unset($this->current, $this->conversations);
    }

    public function compose(): void
    {
        $this->composing = true;
        $this->thread = null;
        $this->resetValidation();
    }

    public function back(): void
    {
        $this->thread = null;
        $this->composing = false;
    }

    public function start(): void
    {
        $this->subject = trim($this->subject);
        $this->body = trim($this->body);
        $this->validate([
            'topic' => ['required', 'in:' . implode(',', array_keys($this->topics))],
            'subject' => ['nullable', 'string', 'max:' . Messages::SUBJECT_MAX],
            'body' => ['required', 'string', 'min:5', 'max:' . Messages::BODY_MAX],
        ], [], ['subject' => __('Subject'), 'body' => __('Message')]);

        try {
            $conversation = Messages::start(auth()->user(), $this->topic, $this->subject, $this->body);
        } catch (DomainException $e) {
            $this->addError('topic', $e->getMessage());

            return;
        }

        $this->reset('subject', 'body');
        $this->open($conversation->id);
        $this->dispatch('ui-toast', variant: 'success', text: __('Message sent. The administrator will reply here.'));
    }

    public function send(): void
    {
        $conversation = $this->current;
        abort_unless($conversation, 404);

        $this->reply = trim($this->reply);
        $this->validate(['reply' => ['required', 'string', 'max:' . Messages::BODY_MAX]], [], ['reply' => __('Message')]);

        try {
            Messages::send($conversation, auth()->user(), $this->reply, fromAdmin: false);
        } catch (DomainException $e) {
            $this->addError('reply', $e->getMessage());

            return;
        }

        $this->reset('reply');
        $this->readId = null;
        unset($this->current, $this->conversations);
    }

    /** Odświeżanie otwartego wątku (wire:poll): nowa odpowiedź admina od razu jest przeczytana. */
    public function refreshThread(): void
    {
        if ($this->current && $this->current->messages->last()?->id !== $this->current->user_read_id) {
            Messages::markRead($this->current, admin: false);
        }
        unset($this->current, $this->conversations);
    }
}; ?>

@php
    $hints = [
        'ban_appeal' => __('Explain why the ban should be lifted. The administrator will read it and decide.'),
        'inactive_appeal' => __('Your team lost its place after 5 matchdays without a tip. Ask to come back and the administrator will decide.'),
        'other' => __('A question, a complaint, an idea or a bug: anything you want to tell the administrator.'),
    ];
    $unread = $this->conversations->where('unread', true)->count();
    $unreadPlayers = $this->unreadPlayers;
    $current = $this->current;
    $detail = $current !== null || $composing;
@endphp

<div class="flex w-full flex-col gap-6">
    <x-page-banner :eyebrow="__('Inbox')" :title="__('Messages')"
        :subtitle="__('Write to the administrator or to other players. Replies come here and as a notification.')">
        <x-slot:aside>
            <div class="flex gap-2">
                <div class="rounded-xl bg-white/10 px-4 py-2 text-center ring-1 ring-white/15">
                    <div class="text-2xl font-black tabular-nums text-white">{{ $this->conversations->count() }}</div>
                    <div class="text-[11px] uppercase tracking-wider text-white/70">{{ __('Conversations') }}</div>
                </div>
                <div class="rounded-xl bg-white/10 px-4 py-2 text-center ring-1 ring-white/15">
                    <div class="text-2xl font-black tabular-nums text-(--club-accent)">{{ $unread + $unreadPlayers }}</div>
                    <div class="text-[11px] uppercase tracking-wider text-white/70">{{ __('Unread') }}</div>
                </div>
            </div>
        </x-slot:aside>
    </x-page-banner>

    {{-- Zakładki skrzynki: administrator albo gracze --}}
    <div class="flex gap-2" role="tablist">
        @foreach (['admin' => [__('Administrator'), 'envelope', $unread], 'gracze' => [__('Players'), 'users', $unreadPlayers]] as $key => [$label, $icon, $count])
            <button type="button" role="tab" aria-selected="{{ $box === $key ? 'true' : 'false' }}" wire:click="switchBox('{{ $key }}')" wire:key="box-{{ $key }}"
                @class([
                    'inline-flex items-center gap-2 rounded-full border px-4 py-2 text-sm font-semibold transition',
                    'border-club bg-club text-club-ink' => $box === $key,
                    'border-ui-line bg-ui-surface hover:bg-ui-raised' => $box !== $key,
                ])>
                <x-ui.icon :name="$icon" variant="mini" class="size-4" />
                {{ $label }}
                @if ($count > 0)
                    <span @class(['grid min-w-5 place-items-center rounded-full px-1 text-[10px] font-bold leading-5', 'bg-club-ink text-club' => $box === $key, 'bg-club text-club-ink' => $box !== $key])>{{ $count }}</span>
                @endif
            </button>
        @endforeach
    </div>

    @if ($box === 'gracze')
        <livewire:pages::home.player-chat />
    @else
    <div class="grid grid-cols-[minmax(0,1fr)] gap-4 lg:grid-cols-[20rem_minmax(0,1fr)] lg:gap-6">
        {{-- Lista wątków (na telefonie schowana, gdy otwarty wątek albo formularz) --}}
        <aside @class(['h-fit space-y-3', 'hidden lg:block' => $detail])>
            <x-ui.btn variant="primary" icon="pencil-square" class="w-full" wire:click="compose">{{ __('New message') }}</x-ui.btn>

            @if ($this->conversations->isNotEmpty())
                <nav class="divide-y divide-ui-line overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm" aria-label="{{ __('Conversations') }}">
                    @foreach ($this->conversations as $conversation)
                        <button type="button" wire:click="open({{ $conversation->id }})" wire:key="conv-{{ $conversation->id }}"
                            @class([
                                'flex w-full items-start gap-3 px-4 py-3 text-start transition',
                                'bg-club/10 shadow-[inset_3px_0_0_var(--color-club)]' => $current?->id === $conversation->id,
                                'hover:bg-ui-raised' => $current?->id !== $conversation->id,
                            ])>
                            <span @class(['mt-1.5 size-2 shrink-0 rounded-full', 'bg-club' => $conversation->unread, 'bg-transparent' => ! $conversation->unread])></span>
                            <span class="min-w-0 flex-1">
                                <span @class(['block truncate text-sm', 'font-black' => $conversation->unread, 'font-semibold' => ! $conversation->unread])>{{ $conversation->subject }}</span>
                                <span class="flex items-center gap-1.5 text-xs text-ui-muted">
                                    <span class="truncate">{{ $conversation->topicLabel() }}</span>
                                    <span>·</span>
                                    <span class="shrink-0">{{ $conversation->last_message_at?->diffForHumans(short: true) }}</span>
                                </span>
                            </span>
                            @if ($conversation->isClosed())
                                <x-ui.badge size="sm" color="zinc">{{ __('Closed') }}</x-ui.badge>
                            @endif
                        </button>
                    @endforeach
                </nav>
            @else
                <x-ui.text class="text-sm">{{ __('No conversations yet.') }}</x-ui.text>
            @endif
        </aside>

        {{-- Wątek, nowa wiadomość albo pusty stan --}}
        <section @class(['min-w-0', 'hidden lg:block' => ! $detail])>
            @if ($composing)
                <div class="space-y-4 rounded-2xl border border-ui-line bg-ui-surface p-5 shadow-sm">
                    <div class="flex items-center gap-2">
                        <button type="button" wire:click="back" class="grid size-8 place-items-center rounded-full text-ui-muted hover:bg-ui-raised lg:hidden" aria-label="{{ __('Back') }}">
                            <x-ui.icon name="arrow-left" variant="mini" />
                        </button>
                        <x-ui.heading size="lg" class="flex items-center gap-2"><x-ui.icon name="pencil-square" variant="mini" class="text-club" />{{ __('New message') }}</x-ui.heading>
                    </div>

                    <form wire:submit="start" class="space-y-4">
                        @if (count($this->topics) > 1)
                            <fieldset class="space-y-2">
                                <legend class="text-sm font-semibold">{{ __('What is it about?') }}</legend>
                                <div class="flex flex-wrap gap-2" role="radiogroup">
                                    @foreach ($this->topics as $value => $label)
                                        <button type="button" role="radio" aria-checked="{{ $topic === $value ? 'true' : 'false' }}" wire:click="$set('topic', @js($value))" wire:key="topic-{{ $value }}"
                                            @class([
                                                'rounded-full border px-3.5 py-1.5 text-sm font-semibold transition',
                                                'border-club bg-club text-club-ink' => $topic === $value,
                                                'border-ui-line hover:bg-ui-raised' => $topic !== $value,
                                            ])>{{ $label }}</button>
                                    @endforeach
                                </div>
                            </fieldset>
                        @endif
                        <x-ui.error name="topic" />

                        @if (isset($hints[$topic]))
                            <x-ui.text class="text-xs">{{ $hints[$topic] }}</x-ui.text>
                        @endif

                        <x-ui.input wire:model="subject" :label="__('Subject')" :placeholder="\App\Models\Conversation::labelFor($topic)" maxlength="{{ \App\Support\Messages::SUBJECT_MAX }}" />
                        <x-ui.textarea wire:model="body" :label="__('Message')" rows="6" maxlength="{{ \App\Support\Messages::BODY_MAX }}" />

                        <x-ui.btn type="submit" variant="primary" icon="paper-airplane" class="w-full sm:w-auto">{{ __('Send') }}</x-ui.btn>
                    </form>
                </div>
            @elseif ($current)
                <div class="flex flex-col overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm" wire:poll.20s="refreshThread">
                    <header class="flex items-center gap-2 border-b border-ui-line px-4 py-3">
                        <button type="button" wire:click="back" class="grid size-8 shrink-0 place-items-center rounded-full text-ui-muted hover:bg-ui-raised lg:hidden" aria-label="{{ __('Back') }}">
                            <x-ui.icon name="arrow-left" variant="mini" />
                        </button>
                        <div class="min-w-0 flex-1">
                            <h2 class="truncate font-bold">{{ $current->subject }}</h2>
                            <p class="text-xs text-ui-muted">{{ $current->topicLabel() }} · {{ __('started :date', ['date' => $current->created_at?->format('d.m.Y')]) }}</p>
                        </div>
                        <x-ui.badge size="sm" :color="$current->isClosed() ? 'zinc' : 'green'">{{ $current->isClosed() ? __('Closed') : __('Open') }}</x-ui.badge>
                    </header>

                    <div class="max-h-[60vh] min-h-48 overflow-y-auto bg-ui-raised/40 px-3 py-4 sm:px-5"
                        x-data x-init="$el.scrollTop = $el.scrollHeight; new MutationObserver(() => $el.scrollTop = $el.scrollHeight).observe($el, { childList: true, subtree: true })">
                        @include('partials.conversation-thread', ['conversation' => $current, 'asAdmin' => false, 'readId' => $readId])
                    </div>

                    @if ($current->isClosed())
                        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-ui-line px-4 py-3 text-sm text-ui-muted">
                            <span>{{ __('The administrator closed this conversation.') }}</span>
                            <x-ui.btn size="sm" icon="pencil-square" wire:click="compose">{{ __('New message') }}</x-ui.btn>
                        </div>
                    @else
                        <form wire:submit="send" class="flex items-end gap-2 border-t border-ui-line p-3">
                            <textarea wire:model="reply" rows="2" maxlength="{{ \App\Support\Messages::BODY_MAX }}" placeholder="{{ __('Write a reply…') }}"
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
                        <x-ui.icon name="envelope" class="mx-auto size-10 text-ui-muted" />
                        <p class="text-sm text-ui-muted">{{ __('Pick a conversation or write a new message.') }}</p>
                    </div>
                </div>
            @endif
        </section>
    </div>
    @endif
</div>
