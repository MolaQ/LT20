{{--
    Szanse na zwycięstwo w trakcie meczu (App\Support\LiveOdds::track) jako zwijany wykres: niebieska linia, każda zmiana
    to ponumerowany punkt (bez minut, protokół ich nie ma), a pod wykresem lista: numer, co się stało, ile procent.
    wire:ignore.self: odświeżenie w trakcie meczu (co 20 s) nie zwija rozwiniętego wykresu.
    Parametry: $history (punkty od pierwszego), $team (czyje szanse), $odds (szanse teraz albo null).
--}}
@php
    $count = count($history);
    $now = $odds['win'] ?? ($history[$count - 1]['win'] ?? null);
    $x = fn (int $i) => $count > 1 ? round($i / ($count - 1) * 100, 2) : 50;
    $y = fn (array $row) => round(100 - (int) $row['win'], 2);
    $line = collect($history)->map(fn ($row, $i) => $x($i).','.$y($row))->implode(' ');
@endphp
<details wire:ignore.self class="group/chart border-t border-ui-line pt-2">
    <summary class="flex cursor-pointer list-none items-center gap-2 text-sm font-semibold [&::-webkit-details-marker]:hidden">
        <x-ui.icon name="chevron-right" variant="micro" class="size-4 text-club transition group-open/chart:rotate-90" />
        <span class="min-w-0 flex-1 truncate text-club">{{ __('Chances of :team to win', ['team' => $team]) }}</span>
        @if ($now !== null)
            <span class="tabular-nums">{{ $now }}%</span>
        @endif
    </summary>
    @if ($count > 1)
        <div class="relative mx-2 mt-4 h-28">
            <svg viewBox="0 0 100 100" preserveAspectRatio="none" class="absolute inset-0 h-full w-full overflow-visible" aria-hidden="true">
                <line x1="0" y1="50" x2="100" y2="50" class="stroke-ui-line" stroke-dasharray="3 3" vector-effect="non-scaling-stroke" />
                <polygon points="0,100 {{ $line }} 100,100" class="fill-club/10" />
                <polyline points="{{ $line }}" fill="none" class="stroke-club" stroke-width="2.5" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
            </svg>
            @foreach ($history as $i => $row)
                @if ($i > 0)
                    <span class="absolute grid size-5 -translate-x-1/2 -translate-y-1/2 place-items-center rounded-full bg-club text-[10px] font-bold text-club-ink ring-2 ring-ui-surface"
                        style="left: {{ $x($i) }}%; top: {{ $y($row) }}%" title="{{ $row['label'] }}: {{ $row['win'] }}%">{{ $i }}</span>
                @endif
            @endforeach
        </div>
        <ol class="mt-3 space-y-1 text-xs text-ui-muted">
            @foreach ($history as $i => $row)
                @if ($i > 0)
                    <li class="flex items-baseline gap-2">
                        <span class="grid size-4 shrink-0 place-items-center rounded-full bg-club text-[9px] font-bold text-club-ink">{{ $i }}</span>
                        <span class="min-w-0 flex-1">{{ $row['label'] }}</span>
                        <span class="shrink-0 font-semibold tabular-nums text-ui-ink">{{ $row['win'] }}%</span>
                    </li>
                @endif
            @endforeach
        </ol>
    @else
        <p class="mt-2 text-xs text-ui-muted">{{ __('No changes since kick-off yet.') }}</p>
    @endif
</details>
