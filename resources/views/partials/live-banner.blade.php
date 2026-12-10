{{--
    NA ŻYWO nad tabelą (App\Support\LiveScore): od gwizdka do przeliczenia kolejki. Dotknięcie rozwija, co już rozliczone,
    a co czeka. liveWatch czyta plik live/state.json (bez PHP) i prosi o nowe dane (livePing) dopiero po zmianie admina albo etapu.
    Parametry: $live (LiveScore::snapshot), $matchday.
--}}
@php
    [$lechGoals, $opponentGoals] = $live['score'];
    $lechHome = (bool) ($live['is_home'] ?? $matchday->is_home);
    $progress = $live['progress'];
    $updated = \App\Support\LiveScore::updatedAt($matchday);
    $sure = 'rounded-lg bg-good-soft px-2 py-0.5 text-xs font-semibold text-good';
    $wait = 'rounded-lg px-2 py-0.5 text-xs font-semibold text-club outline-dashed outline-[1.5px] -outline-offset-[1.5px] outline-club/50 bg-lech-50 dark:bg-lech-950/40';
    $openQuestions = $progress['questions'] - $progress['questions_settled'];
@endphp
<details x-data="liveWatch" class="group overflow-hidden rounded-2xl ui-glow">
    <summary class="live-sweep flex cursor-pointer list-none items-center gap-3 px-4 py-3 text-white [&::-webkit-details-marker]:hidden">
        <span class="live-dot size-3 shrink-0 rounded-full bg-red-500"></span>
        <span class="min-w-0">
            <span class="block font-display text-2xl font-bold leading-none tracking-[.12em]">{{ __('LIVE') }}</span>
            <span class="mt-0.5 block truncate text-xs text-white/80">
                {{ \App\Support\LiveScore::phaseLabel($live['phase']) }}<x-live-minute :matchday="$matchday" prefix=" · " /> · {{ __('tap to see what is settled') }}
            </span>
        </span>
        <span class="ms-auto shrink-0 rounded-lg bg-white/15 px-2.5 py-0.5 font-display text-2xl font-bold tabular-nums">
            {{-- Wynik w kolejności gospodarz:gość: na wyjeździe „Lech” stoi po wyniku --}}
            @if ($lechHome)
                <span class="me-1 text-xs font-semibold uppercase opacity-80">Lech</span>{{ $lechGoals }}:{{ $opponentGoals }}
            @else
                {{ $opponentGoals }}:{{ $lechGoals }}<span class="ms-1 text-xs font-semibold uppercase opacity-80">Lech</span>
            @endif
        </span>
        <x-ui.icon name="chevron-down" variant="micro" class="shrink-0 opacity-70 transition group-open:rotate-180" />
    </summary>
    <div class="space-y-2 rounded-b-2xl border border-t-0 border-ui-line bg-ui-surface px-4 py-3">
        <p class="text-xs font-semibold uppercase tracking-wide text-ui-muted">{{ __('Already settled') }}</p>
        <div class="flex flex-wrap gap-1.5">
            @if ($progress['squad'])
                <span class="{{ $sure }}">{{ __('Lech line-up') }}</span>
            @endif
            <span class="{{ $sure }}">{{ __('Goals and assists: :count', ['count' => $progress['goals'] + $progress['assists']]) }}</span>
            <span class="{{ $sure }}">{{ __('Questions: :settled of :total', ['settled' => $progress['questions_settled'], 'total' => $progress['questions']]) }}</span>
            @if ($progress['conceded'])
                <span class="rounded-lg bg-bad-soft px-2 py-0.5 text-xs font-semibold text-bad">{{ __('Clean sheets lost') }}</span>
            @elseif ($progress['final'])
                <span class="{{ $sure }}">{{ __('Clean sheets') }}</span>
            @endif
            @if ($progress['final'])
                <span class="{{ $sure }}">{{ __('Match result') }}</span>
            @endif
        </div>
        <p class="text-xs font-semibold uppercase tracking-wide text-ui-muted">{{ __('Still waiting') }}</p>
        <div class="flex flex-wrap gap-1.5">
            @unless ($progress['final'])
                <span class="{{ $wait }}">{{ __('Match result') }}</span>
                @unless ($progress['conceded'])
                    <span class="{{ $wait }}">{{ __('Clean sheets') }}</span>
                @endunless
            @endunless
            @if ($openQuestions > 0)
                <span class="{{ $wait }}">{{ __('Questions: :count', ['count' => $openQuestions]) }}</span>
            @endif
            <span class="{{ $wait }}">{{ __('Matchday recalculation') }}</span>
        </div>
        <p class="text-xs text-ui-muted">
            {{ __('Tables and matches count as if the match ended now. Points in a dashed frame can still change.') }}
            @if ($updated)
                {{ __('Last update :time.', ['time' => $updated->diffForHumans()]) }}
            @endif
        </p>
        @if (\App\Support\Modules::enabled(\App\Support\Modules::LIVE_STUDIO))
        <a href="{{ route('live-studio') }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-club hover:underline">{{ __('Open the live studio') }} →</a>
        @endif
    </div>
</details>
