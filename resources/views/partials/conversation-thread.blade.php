{{--
    Wiadomości jednego wątku gracz ↔ administrator jako dymki czatu (strona Wiadomości i panel admina).
    Własne wiadomości po prawej w barwach klubu, drugiej strony po lewej. Kreska „Nowe” nad pierwszą nieprzeczytaną.
    Zmienne: $conversation (z messages.author), $asAdmin (ogląda admin), $readId (ostatnia wiadomość przeczytana przed otwarciem; null po własnej odpowiedzi albo przy pierwszym otwarciu: bez kreski).
--}}
@php
    $newShown = false;
@endphp

<ol class="flex flex-col gap-3" aria-live="polite">
    @foreach ($conversation->messages as $message)
        @php
            $mine = $message->from_admin === $asAdmin;
            $isNew = ! $mine && ! $newShown && $readId !== null && $message->id > $readId;
            $newShown = $newShown || $isNew;
            $who = $message->from_admin
                ? ($asAdmin ? ($message->author?->name ?? __('Administrator')) : __('Administrator'))
                : ($conversation->user?->team_name ?: $conversation->user?->name);
        @endphp
        @if ($isNew)
            <li class="flex items-center gap-2 text-[11px] font-bold uppercase tracking-wider text-club" wire:key="new-{{ $message->id }}">
                <span class="h-px flex-1 bg-club/40"></span>{{ __('New') }}<span class="h-px flex-1 bg-club/40"></span>
            </li>
        @endif
        <li wire:key="msg-{{ $message->id }}" @class(['flex max-w-[85%] flex-col gap-1 sm:max-w-[75%]', 'self-end items-end' => $mine, 'self-start items-start' => ! $mine])>
            <span class="flex items-center gap-1.5 px-1 text-[11px] text-ui-muted">
                @if ($message->from_admin)<x-ui.icon name="shield-check" variant="micro" class="size-3.5 text-club" />@endif
                <span class="font-semibold">{{ $who }}</span>
                <time datetime="{{ $message->created_at?->toIso8601String() }}" title="{{ $message->created_at?->format('d.m.Y H:i') }}">{{ $message->created_at?->diffForHumans() }}</time>
            </span>
            <div @class([
                'whitespace-pre-line break-words rounded-2xl px-3.5 py-2.5 text-sm shadow-sm',
                'rounded-br-md bg-club text-club-ink' => $mine,
                'rounded-bl-md border border-ui-line bg-ui-surface text-ui-ink' => ! $mine,
            ])>{{ $message->body }}</div>
        </li>
    @endforeach
</ol>
