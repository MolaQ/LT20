{{--
    Karta meczu pucharowego (Puchar Polski i faza pucharowa pucharów europejskich na stronie wyników).
    W barwach rozgrywek (CompetitionColors, jak karty kolejek lig, 02.12.2026): granatowe tło Pucharu Polski,
    zwycięzca pogrubiony na jaśniejszym tle z wynikiem w kolorze akcentu (bez paska z boku), przegrany przygaszony. Bez zielonego i czerwonego.
    Remis rozstrzygnięty czasem typu jako „po karnych” w wierszu zwycięzcy (bez dodatkowej linii, karty równej wysokości). Mecz zalogowanego gracza w bursztynowej ramce.
    Parametry: $fixture (Fixture z home/away.seasonTeam), $mine (mecz zalogowanego gracza), $colorKey (domyślnie 'cup').
--}}
@php
    $played = $fixture->isPlayed();
    $sides = [
        ['entry' => $fixture->home, 'entry_id' => $fixture->home_entry_id, 'seat' => $fixture->home_seat, 'goals' => $fixture->home_goals],
        ['entry' => $fixture->away, 'entry_id' => $fixture->away_entry_id, 'seat' => $fixture->away_seat, 'goals' => $fixture->away_goals],
    ];
@endphp
<button type="button" wire:click="showFixture({{ $fixture->id }})" title="{{ __('Match details') }}"
    style="{{ \App\Support\CompetitionColors::style($colorKey ?? 'cup') }} background-image: repeating-linear-gradient(115deg, rgb(255 255 255 / 0.05) 0 14px, transparent 14px 28px), linear-gradient(140deg, var(--c-bg1), var(--c-bg2)); color: var(--c-ink);"
    class="{{ $mine ? 'ring-2 ring-amber-400 ring-offset-2 ring-offset-ui-surface' : 'ring-1 ring-black/10' }} {{ \App\Support\Pennant::stakeClass($fixture->id) }} group flex w-full flex-col overflow-hidden rounded-xl text-left text-sm shadow-md transition hover:-translate-y-px hover:shadow-lg">
    @foreach ($sides as $side)
        @php
            $won = $played && $fixture->winner_entry_id && $fixture->winner_entry_id === $side['entry_id'];
            $lost = $played && $fixture->winner_entry_id && !$won;
        @endphp
        <div @class([
                'flex items-center gap-2 px-2.5 py-1.5',
                'border-b border-b-white/10' => $loop->first,
                'bg-white/10 font-bold' => $won,
                'opacity-50' => $lost,
            ])>
            <span class="w-7 shrink-0 rounded bg-black/25 py-0.5 text-center text-[11px] font-semibold tabular-nums opacity-80">{{ $side['seat'] }}</span>
            <span class="flex min-w-0 flex-1 items-center gap-1.5">
                <x-crest :team="$side['entry']?->seasonTeam" :size="18" />
                <span class="truncate {{ $side['entry']?->seasonTeam?->is_bot ? 'italic' : '' }}">{{ $side['entry']?->seasonTeam->name ?? __('Seat :number', ['number' => $side['seat']]) }}</span>
                <x-champion-trophies :team="$side['entry']?->seasonTeam" :size="14" />
            </span>
            @if ($won && $fixture->decided_by_time)
                {{-- „po karnych” w wierszu zwycięzcy, bez osobnej linii: wszystkie karty w drabince mają równą wysokość --}}
                <span class="shrink-0 whitespace-nowrap text-[11px] font-normal italic opacity-80">{{ __('after penalties') }}</span>
            @endif
            @if ($won)
                <x-ui.icon name="chevron-double-right" variant="micro" class="comp-accent shrink-0" />
            @endif
            @if ($won)
                <span class="comp-badge min-w-7 shrink-0 rounded-md px-1 text-center text-sm font-black leading-5 tabular-nums" style="border-width: 2px">{{ $side['goals'] }}</span>
            @else
                <span class="min-w-7 shrink-0 text-center font-bold tabular-nums {{ $played ? '' : 'opacity-50' }}">{{ $side['goals'] ?? '–' }}</span>
            @endif
        </div>
    @endforeach
</button>
