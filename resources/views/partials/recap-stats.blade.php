{{--
    Graficzna część podsumowania kolejki (newsy rodzaju News::RECAP, App\Support\MatchRecap::stats): tablica wyniku,
    liczby typów, a w pełnym widoku także podział typów, najczęstsze wyniki, pytania i najlepsi strzelcy.
    Liczone z danych kolejki, więc działa w starych i nowych podsumowaniach bez zmiany treści newsa.
    Parametry: $stats (MatchRecap::stats), $full (pełny widok newsa zamiast karty na stronie głównej).
--}}
@php
    [$resultLabel, $resultClass] = match ($stats['result']) {
        'win' => [__('Victory'), 'bg-good text-white'],
        'draw' => [__('Tie'), 'bg-ui-raised text-ui-ink'],
        default => [__('Defeat'), 'bg-bad text-white'],
    };
    $club = (string) config('club.short_name');
@endphp
<div class="space-y-4 px-5 pt-4">
    {{-- Tablica wyniku --}}
    <div class="flex items-center justify-center gap-3 rounded-xl bg-ui-raised/60 px-3 py-3">
        <span class="min-w-0 flex-1 text-right text-sm font-bold leading-tight">{{ $stats['home'] }}</span>
        <span class="shrink-0 rounded-lg bg-club px-3 py-1 font-display text-2xl font-black tabular-nums text-club-ink">{{ $stats['home_goals'] }}:{{ $stats['away_goals'] }}</span>
        <span class="min-w-0 flex-1 text-sm font-bold leading-tight">{{ $stats['away'] }}</span>
    </div>

    {{-- Liczby typów --}}
    <div @class(['grid gap-2 text-center', 'grid-cols-2 sm:grid-cols-4' => $full, 'grid-cols-2' => ! $full])>
        <div class="flex flex-col items-center justify-center rounded-xl px-1 py-2 {{ $resultClass }}">
            <span class="max-w-full truncate text-[10px] font-semibold uppercase tracking-wide opacity-80">{{ $club }}</span>
            <span class="text-sm font-bold leading-tight">{{ $resultLabel }}</span>
        </div>
        @foreach ([[__('Tips'), $stats['tips']], [__('Exact score'), $stats['exact']], [__('Outcome'), $stats['outcome'].'%']] as [$label, $value])
            <div class="flex flex-col items-center justify-center rounded-xl border border-ui-line px-1 py-2">
                <span class="max-w-full text-[10px] font-semibold uppercase leading-tight text-ui-muted">{{ $label }}</span>
                <span class="font-display text-lg font-bold leading-tight tabular-nums">{{ $value }}</span>
            </div>
        @endforeach
    </div>

    @if ($full)
        @if ($stats['tips'] > 0)
            {{-- Podział typów: wygrana Lecha, remis, wygrana rywala --}}
            <section class="space-y-1.5">
                <h2 class="text-xs font-bold uppercase tracking-wide text-ui-muted">{{ __('How the fans tipped') }}</h2>
                <div class="flex h-3 overflow-hidden rounded-full bg-ui-raised">
                    <span class="bg-club" style="width: {{ $stats['split']['lech'] }}%"></span>
                    <span class="bg-zinc-400 dark:bg-zinc-500" style="width: {{ $stats['split']['draw'] }}%"></span>
                    <span class="bg-bad/70" style="width: {{ $stats['split']['opponent'] }}%"></span>
                </div>
                <div class="flex justify-between gap-2 text-xs">
                    <span><b class="text-club">{{ $stats['split']['lech'] }}%</b> {{ $club }}</span>
                    <span><b>{{ $stats['split']['draw'] }}%</b> {{ __('draw') }}</span>
                    <span><b class="text-bad">{{ $stats['split']['opponent'] }}%</b> {{ __('rival') }}</span>
                </div>
            </section>
        @endif

        @if ($stats['scores'] !== [])
            {{-- Najczęstsze typy jako paski; trafiony wynik na zielono --}}
            <section class="space-y-1.5">
                <h2 class="text-xs font-bold uppercase tracking-wide text-ui-muted">{{ __('Most popular tips') }}</h2>
                @php $top = max(1, max(array_column($stats['scores'], 'percent'))); @endphp
                @foreach ($stats['scores'] as $row)
                    <div class="flex items-center gap-2 text-sm">
                        <span class="w-10 shrink-0 font-display font-bold tabular-nums">{{ $row['score'] }}</span>
                        <span class="h-2.5 flex-1 overflow-hidden rounded-full bg-ui-raised">
                            <span @class(['block h-full rounded-full', 'bg-good' => $row['hit'], 'bg-club/70' => !$row['hit']]) style="width: {{ round($row['percent'] * 100 / $top) }}%"></span>
                        </span>
                        <span class="w-10 shrink-0 text-right text-xs font-semibold tabular-nums">{{ $row['percent'] }}%</span>
                        @if ($row['hit'])
                            <x-ui.icon name="check-circle" variant="micro" class="size-4 shrink-0 text-good" />
                        @else
                            <span class="size-4 shrink-0"></span>
                        @endif
                    </div>
                @endforeach
            </section>
        @endif

        @if ($stats['questions'] !== [])
            {{-- Pytania: poprawna odpowiedź i ilu kibiców trafiło --}}
            <section class="space-y-1.5">
                <h2 class="text-xs font-bold uppercase tracking-wide text-ui-muted">{{ __('Questions of the matchday') }}</h2>
                @foreach ($stats['questions'] as $q)
                    <div class="rounded-lg border border-ui-line px-3 py-2 text-sm">
                        <div class="flex items-start justify-between gap-2">
                            <span class="min-w-0">{{ $q['text'] }}</span>
                            <span @class(['shrink-0 rounded-md px-1.5 py-0.5 text-xs font-bold', 'bg-good-soft text-good' => $q['correct'], 'bg-bad-soft text-bad' => !$q['correct']])>{{ $q['correct'] ? __('Yes') : __('No') }}</span>
                        </div>
                        <div class="mt-1.5 flex items-center gap-2">
                            <span class="h-1.5 flex-1 overflow-hidden rounded-full bg-ui-raised"><span class="block h-full rounded-full bg-club/70" style="width: {{ $q['right'] }}%"></span></span>
                            <span class="shrink-0 text-xs text-ui-muted">{{ __(':percent% answered right', ['percent' => $q['right']]) }}</span>
                        </div>
                    </div>
                @endforeach
            </section>
        @endif

        @if ($stats['scorers'] !== [])
            {{-- Najlepsi strzelcy kolejki --}}
            <section class="space-y-1.5">
                <h2 class="text-xs font-bold uppercase tracking-wide text-ui-muted">{{ __('Best of the matchday') }}</h2>
                <ol class="grid gap-1.5 sm:grid-cols-2">
                    @foreach ($stats['scorers'] as $i => $s)
                        <li class="flex items-center gap-2 rounded-lg bg-ui-raised/60 px-3 py-1.5 text-sm">
                            <span @class(['grid size-6 shrink-0 place-items-center rounded-full text-xs font-bold', 'bg-amber-400 text-amber-950' => $i === 0, 'bg-ui-surface text-ui-muted' => $i > 0])>{{ $i + 1 }}</span>
                            <span class="min-w-0 flex-1 truncate font-semibold">{{ $s['name'] }}</span>
                            <span class="shrink-0 font-display font-bold tabular-nums">{{ $s['goals'] }}</span>
                        </li>
                    @endforeach
                </ol>
            </section>
        @endif
    @endif
</div>
