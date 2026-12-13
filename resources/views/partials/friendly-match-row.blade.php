{{--
    Wiersz sparingu w panelu obok tabeli sparingów (11.12.2026): gospodarz, wynik albo –:–, gość; własny mecz w bursztynowej ramce.
    Parametry: $friendly (Friendly z challenger, opponent, opponentBot), $mine.
--}}
@php
    $fPlayed = $friendly->settled_at !== null;
    $homeWon = $fPlayed && $friendly->challenger_goals > $friendly->opponent_goals;
    $awayWon = $fPlayed && $friendly->opponent_goals > $friendly->challenger_goals;
@endphp
{{-- Klik otwiera szczegóły sparingu (13.12.2026, pages::home.friendly-modal); nazwy w dwóch liniach zamiast ucinania --}}
<button type="button" wire:key="ffx-{{ $friendly->id }}" wire:click="$dispatch('show-friendly', { id: {{ $friendly->id }} })" title="{{ __('Match details') }}"
    class="{{ $mine ? 'ring-2 ring-amber-400' : '' }} grid w-full cursor-pointer grid-cols-[1fr_auto_1fr] items-center gap-2 rounded-lg bg-black/20 px-2 py-1.5 text-left text-sm transition hover:bg-black/30">
    <span class="flex min-w-0 items-center justify-end gap-1 {{ $homeWon ? 'font-bold' : 'opacity-85' }}">
        <span class="line-clamp-2 break-words text-right leading-tight">{{ \App\Support\Friendlies::teamName($friendly->challenger) }}</span>
        <x-crest :team="$friendly->challenger" :size="14" />
    </span>
    @if ($fPlayed)
        <span class="comp-badge min-w-14 rounded-md px-2 py-0.5 text-center text-base font-black tabular-nums shadow">{{ (int) $friendly->challenger_goals }}:{{ (int) $friendly->opponent_goals }}</span>
    @else
        <span class="min-w-14 rounded-md border border-dashed border-current px-2 py-0.5 text-center text-base font-bold tabular-nums opacity-60">–:–</span>
    @endif
    <span class="flex min-w-0 items-center gap-1 text-left {{ $awayWon ? 'font-bold' : 'opacity-85' }}">
        @if ($friendly->opponent_bot_id)
            <x-crest :bot="true" :size="14" />
        @else
            <x-crest :team="$friendly->opponent" :size="14" />
        @endif
        <span class="line-clamp-2 break-words leading-tight {{ $friendly->opponent_bot_id ? 'italic' : '' }}">{{ $friendly->rivalName((int) $friendly->challenger_id) }}</span>
    </span>
</button>
