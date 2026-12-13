{{--
    Karta sparingu w zakładce „Mecze” (11.12.2026), jak karta meczu Pucharu Polski (partials/cup-fixture-card): dwa wiersze,
    z lewej numer na liście sezonu (bieżące wyniki), zwycięzca pogrubiony, przegrany przygaszony, własny mecz w bursztynowej ramce.
    Parametry: $friendly, $mine.
--}}
@php
    $played = $friendly->settled_at !== null;
    $sides = [
        ['user' => $friendly->challenger, 'id' => (int) $friendly->challenger_id, 'bot' => false, 'name' => \App\Support\Friendlies::teamName($friendly->challenger), 'goals' => $friendly->challenger_goals],
        ['user' => $friendly->opponent, 'id' => (int) $friendly->opponent_id, 'bot' => $friendly->opponent_bot_id !== null, 'name' => $friendly->rivalName((int) $friendly->challenger_id), 'goals' => $friendly->opponent_goals],
    ];
@endphp
<div style="{{ \App\Support\CompetitionColors::style('friendlies') }} background-image: repeating-linear-gradient(115deg, rgb(255 255 255 / 0.05) 0 14px, transparent 14px 28px), linear-gradient(140deg, var(--c-bg1), var(--c-bg2)); color: var(--c-ink);"
    class="{{ $mine ? 'ring-2 ring-amber-400 ring-offset-2 ring-offset-ui-surface' : 'ring-1 ring-black/10' }} flex w-full flex-col overflow-hidden rounded-xl text-sm shadow-md">
    {{-- Szczegóły sparingu (13.12.2026): przycisk pod kartą otwiera pages::home.friendly-modal --}}
    @foreach ($sides as $i => $side)
        @php
            $other = $sides[1 - $i];
            $won = $played && (int) $side['goals'] > (int) $other['goals'];
            $lost = $played && (int) $side['goals'] < (int) $other['goals'];
            $no = $side['bot'] ? null : ($this->friendlyList[$side['id']] ?? null);
        @endphp
        <div @class(['flex items-center gap-2 px-2.5 py-1.5', 'border-b border-b-white/10' => $loop->first, 'bg-white/10 font-bold' => $won, 'opacity-50' => $lost])>
            <span class="w-8 shrink-0 rounded bg-black/25 py-0.5 text-center text-[10px] font-semibold tabular-nums opacity-80">{{ $no ? '#'.$no : '–' }}</span>
            <span class="flex min-w-0 flex-1 items-center gap-1.5">
                @if ($side['bot'])
                    <x-crest :bot="true" :size="18" />
                @else
                    <x-crest :team="$side['user']" :size="18" />
                @endif
                @if ($side['user'] && ! $side['bot'])
                    <a href="{{ route('team.show', $side['user']) }}" wire:navigate class="truncate hover:underline">{{ $side['name'] }}</a>
                @else
                    <span class="truncate italic">{{ $side['name'] }}</span>
                @endif
            </span>
            <span class="comp-badge min-w-7 rounded px-1.5 py-0.5 text-center font-black tabular-nums">{{ $played ? (int) $side['goals'] : '–' }}</span>
        </div>
    @endforeach
    <button type="button" wire:click="$dispatch('show-friendly', { id: {{ $friendly->id }} })" class="border-t border-t-white/10 px-2.5 py-1 text-left text-xs font-semibold opacity-80 transition hover:bg-white/10 hover:opacity-100">{{ __('Match details') }} →</button>
</div>
