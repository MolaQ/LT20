{{--
    Pojedynek o Niebieski proporzec (27.12.2026, strona główna obok Pojedynku kolejki): posiadacz po lewej, pretendent
    po prawej, rozgrywki i kolejka, a po meczu wynik i kto ma proporzec. Klik w mecz otwiera okno pojedynku, link na dole
    prowadzi do historii proporca. $match z App\Support\Pennant::matchOf, $compact: karta stoi obok drugiej (mniejsze napisy).
--}}
@php
    $played = $match['holder_goals'] !== null && $match['rival_goals'] !== null;
    $sides = [
        ['team' => $match['holder'], 'goals' => $match['holder_goals'], 'note' => $played ? __('Holder') : __('Defends the pennant'), 'align' => 'items-end text-right'],
        ['team' => $match['rival'], 'goals' => $match['rival_goals'], 'note' => __('Rival'), 'align' => 'items-start text-left'],
    ];
    $verdict = match ($match['outcome']) {
        \App\Support\Pennant::DEFENDED => __(':team defended the pennant', ['team' => $match['holder']?->name]),
        \App\Support\Pennant::CAPTURED => __(':team took the pennant', ['team' => $match['rival']?->name]),
        default => null,
    };
@endphp
<div class="pennant-banner relative flex h-full flex-col overflow-hidden rounded-2xl shadow-md">
    <button type="button" wire:click="$dispatch('show-duel', { id: {{ (int) $match['fixture_id'] }} })" title="{{ __('Match details') }}"
        class="group relative block w-full flex-1 px-4 pb-3 pt-4 text-left transition hover:bg-white/[.04] sm:px-6 sm:pt-5">
        <div class="relative mb-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-0.5 text-[11px] font-bold uppercase tracking-widest">
            <span class="flex items-center gap-2"><span class="pennant-mini inline-flex w-7">{!! \App\Support\Pennant::flag() !!}</span>{{ __('Duel for the Blue pennant') }}</span>
            <span class="truncate opacity-80">{{ $match['competition'] }} &middot; {{ __('Matchday :number', ['number' => $match['number']]) }}</span>
        </div>
        <div class="relative mx-auto grid max-w-3xl grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-start gap-2 sm:gap-6">
            @foreach ($sides as $i => $side)
                @if ($i === 1)
                    <div class="self-center text-center">
                        @if ($played)
                            <span class="inline-block min-w-14 rounded-xl bg-white/15 px-2 py-1 font-display text-2xl font-black tabular-nums shadow ring-1 ring-white/30 sm:min-w-20 sm:px-3 sm:text-3xl">{{ $match['holder_goals'] }}:{{ $match['rival_goals'] }}</span>
                        @else
                            <span class="font-display text-2xl font-black opacity-80">VS</span>
                        @endif
                    </div>
                @endif
                <div class="flex min-w-0 flex-col gap-1.5 {{ $side['align'] }}">
                    <x-crest :team="$side['team']" :size="56" class="drop-shadow-lg sm:my-1" />
                    {{-- Podpis pod herbem, przed nazwą: oba stoją na tej samej wysokości, nawet gdy nazwa ma dwie linie --}}
                    <span class="text-[11px] font-semibold uppercase tracking-wider opacity-80">{{ $side['note'] }}</span>
                    <span class="line-clamp-2 w-full break-words font-display text-sm font-bold leading-tight {{ $compact ? 'sm:text-xl' : 'sm:text-2xl' }}">{{ $side['team']?->name }}</span>
                </div>
            @endforeach
        </div>
        @if ($verdict)
            <p class="relative mt-3 text-center text-sm font-semibold">{{ $verdict }}{{ $match['decided_by_time'] ? ' · ' . __('decided by tip time') : '' }}</p>
        @endif
    </button>
    <a href="{{ route('pennant') }}" wire:navigate class="relative flex items-center justify-end gap-2 border-t border-white/15 sm:justify-between px-4 py-2 text-xs font-semibold text-white/85 transition hover:bg-white/[.06] hover:text-white sm:px-6">
        <span class="hidden sm:inline">{{ __('Who won it on the way, matchdays and days held') }}</span>
        <span class="flex shrink-0 items-center gap-1">{{ __('Pennant history') }}<x-ui.icon name="chevron-right" variant="micro" /></span>
    </a>
</div>
