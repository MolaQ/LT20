{{--
    Zakładka „Sparingi” na stronie wyników (11.12.2026): tabela sezonu w karcie jak tabela ligi (Friendlies::ranking:
    3 pkt za wygraną, 1 za remis, umówione sparingi od razu w tabeli) i sparingi wybranej kolejki w karcie jak mecze
    kolejki, w barwach CompetitionColors 'friendlies'. Nazwa drużyny otwiera jej profil.
    Zmienne: $round (z pages::results).
--}}
@php
    $fStyle = \App\Support\CompetitionColors::style('friendlies');
    $fCard = $fStyle . ' background-image: repeating-linear-gradient(115deg, rgb(255 255 255 / 0.05) 0 14px, transparent 14px 28px), linear-gradient(140deg, var(--c-bg1), var(--c-bg2)); color: var(--c-ink); border: 2px solid var(--c-accent);';
    $fIcon = \App\Support\HallOfFame::iconUrls()[\App\Support\HallOfFame::FRIENDLIES] ?? null;
    $fMe = auth()->id();
    $fChampion = $this->friendliesChampion;
@endphp
<div class="grid grid-cols-[minmax(0,1fr)] gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
    {{-- ============ Tabela sparingów ============ --}}
    <section data-share-target class="self-start overflow-hidden rounded-2xl p-1 shadow-md lg:self-stretch" style="{{ $fCard }}">
        <header class="flex items-center justify-between gap-2.5 px-3 pb-1.5 pt-2">
            <div>
                <h3 class="font-display text-base font-bold leading-tight">{{ __('Friendly matches') }}</h3>
                <p class="text-[11px] uppercase tracking-wider opacity-80">{{ __('Table') }} · {{ $this->season->title }}</p>
            </div>
            <x-share-image :title="__('Friendly matches').' · '.__('Table').' · '.$this->season->title" class="ms-auto" />
            <span class="comp-badge flex size-14 shrink-0 items-center justify-center rounded-full shadow">
                @if ($fIcon)
                    <img loading="lazy" decoding="async" src="{{ $fIcon }}" alt="{{ __('Trophy') }}" title="{{ __('Friendlies champion') }}" class="size-12 object-contain drop-shadow">
                @else
                    <x-ui.icon name="trophy" variant="micro" />
                @endif
            </span>
        </header>
        <div class="overflow-x-auto">
            <table class="w-full border-separate border-spacing-0 text-sm">
                <thead class="text-[11px] font-semibold uppercase tracking-wide opacity-80">
                    <tr>
                        <th class="px-3 py-1.5 text-right">#</th>
                        <th class="px-2 py-1.5 text-left">{{ __('Team') }}</th>
                        <th class="px-1.5 py-1.5 text-right" title="{{ __('Matches played') }}">{{ __('P') }}</th>
                        <th class="px-1.5 py-1.5 text-right" title="{{ __('Won') }}">{{ __('W') }}</th>
                        <th class="px-1.5 py-1.5 text-right" title="{{ __('Drawn') }}">{{ __('D') }}</th>
                        <th class="px-1.5 py-1.5 text-right" title="{{ __('Lost') }}">{{ __('L') }}</th>
                        <th class="px-1.5 py-1.5 text-right" title="{{ __('Goals') }}">{{ __('Goals') }}</th>
                        <th class="px-3 py-1.5 text-right">{{ __('Pts') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-ui-surface text-ui-ink">
                    @forelse ($this->friendliesTable as $index => $row)
                        @php
                            // Prowadzący (po sezonie Król Sparingów) ze złotą belką jak mistrz ligi.
                            $fLeader = $index === 0 && $row['points'] > 0;
                        @endphp
                        <tr wire:key="frow-{{ $row['user']->id }}"
                            class="transition-colors hover:bg-black/[.03] dark:hover:bg-white/[.04] [&>td]:border-b [&>td]:border-zinc-200/80 last:[&>td]:border-b-0 dark:[&>td]:border-white/10 {{ $row['user']->id === $fMe ? 'bg-club/10 font-bold' : '' }}">
                            <td class="{{ $fLeader ? 'shadow-[inset_4px_0_0_#fbbf24]' : '' }} px-3 py-1.5 text-right tabular-nums text-ui-muted">{{ $index + 1 }}.</td>
                            <td class="max-w-56 px-2 py-1.5">
                                <span class="flex min-w-0 items-center gap-1.5">
                                    <x-crest :team="$row['user']" :size="18" />
                                    <a href="{{ route('team.show', $row['user']) }}" wire:navigate class="min-w-0 truncate hover:text-club hover:underline">{{ \App\Support\Friendlies::teamName($row['user']) }}</a>
                                </span>
                            </td>
                            <td class="px-1.5 py-1.5 text-right tabular-nums">{{ $row['played'] }}</td>
                            <td class="px-1.5 py-1.5 text-right tabular-nums">{{ $row['won'] }}</td>
                            <td class="px-1.5 py-1.5 text-right tabular-nums">{{ $row['drawn'] }}</td>
                            <td class="px-1.5 py-1.5 text-right tabular-nums">{{ $row['lost'] }}</td>
                            <td class="px-1.5 py-1.5 text-right tabular-nums">{{ $row['for'] }}:{{ $row['against'] }}</td>
                            <td class="px-3 py-1.5 text-right font-bold tabular-nums">{{ $row['points'] }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-3 py-4 text-center text-sm text-ui-muted">{{ __('No friendlies played in this season yet.') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <footer class="space-y-1.5 px-2 pb-1.5 pt-2.5 text-xs">
            <p class="flex flex-wrap gap-4 opacity-90">
                <span class="flex items-center gap-1"><span class="inline-block h-3 w-1 bg-amber-400"></span>{{ __('Friendlies champion') }}</span>
                @if ($fChampion?->user)
                    <span class="font-semibold">{{ __('Won by :team.', ['team' => \App\Support\Friendlies::teamName($fChampion->user)]) }}</span>
                @endif
            </p>
            <p class="italic opacity-85">{{ __('One table for everyone who plays friendlies: 3 points for a win, 1 for a draw. The best team at the end of the season wins the Friendlies champion trophy.') }}</p>
        </footer>
    </section>

    {{-- ============ Sparingi kolejki ============ --}}
    <section data-share-target class="flex flex-col gap-1.5 self-start overflow-hidden rounded-2xl p-2 shadow-md lg:self-stretch" style="{{ $fCard }}">
        <header class="flex items-center justify-between gap-2 px-1 pb-1">
            <h3 class="text-sm font-semibold uppercase tracking-wider">{{ __('Matchday :number', ['number' => $round]) }}</h3>
            <div class="flex items-center gap-2">
                @if ($this->friendlyMatches->isNotEmpty())
                    <span class="comp-accent text-[11px] font-bold tabular-nums">{{ trans_choice(':count match|:count matches', $this->friendlyMatches->count(), ['count' => $this->friendlyMatches->count()]) }}</span>
                @endif
                <x-share-image :title="__('Matchday :number', ['number' => $round]).' · '.__('Friendly matches')" />
            </div>
        </header>

        @forelse ($this->friendlyMatches as $friendly)
            @php
                $fPlayed = $friendly->settled_at !== null;
                $fMine = $fMe !== null && in_array($fMe, [(int) $friendly->challenger_id, (int) $friendly->opponent_id], true);
                $homeWon = $fPlayed && $friendly->challenger_goals > $friendly->opponent_goals;
                $awayWon = $fPlayed && $friendly->opponent_goals > $friendly->challenger_goals;
            @endphp
            <div wire:key="ffx-{{ $friendly->id }}"
                class="{{ $fMine ? 'ring-2 ring-amber-400' : '' }} grid w-full grid-cols-[1fr_auto_1fr] items-center gap-2 rounded-lg bg-black/20 px-2 py-1.5 text-sm">
                <span class="flex min-w-0 items-center justify-end gap-1 {{ $homeWon ? 'font-bold' : 'opacity-85' }}">
                    <span class="truncate">{{ \App\Support\Friendlies::teamName($friendly->challenger) }}</span>
                </span>
                @if ($fPlayed)
                    <span class="comp-badge min-w-14 rounded-md px-2 py-0.5 text-center text-base font-black tabular-nums shadow">{{ (int) $friendly->challenger_goals }}:{{ (int) $friendly->opponent_goals }}</span>
                @else
                    <span class="min-w-14 rounded-md border border-dashed border-current px-2 py-0.5 text-center text-base font-bold tabular-nums opacity-60">–:–</span>
                @endif
                <span class="flex min-w-0 items-center gap-1 text-left {{ $awayWon ? 'font-bold' : 'opacity-85' }}">
                    <span class="truncate {{ $friendly->opponent_bot_id ? 'italic' : '' }}">{{ $friendly->rivalName((int) $friendly->challenger_id) }}</span>
                </span>
            </div>
        @empty
            <div class="px-1 text-sm opacity-80">{{ __('No friendlies in this matchday.') }}</div>
        @endforelse

        @auth
            <a href="{{ route('friendlies') }}" wire:navigate class="comp-accent mt-1 px-1 text-xs font-bold hover:underline">{{ __('Arrange a friendly') }} →</a>
        @endauth
    </section>
</div>
