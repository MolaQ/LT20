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
{{-- Dwie zakładki (11.12.2026): tabela z meczami kolejki obok (własne na stałe, reszta rotuje) i wszystkie mecze kolejki
     w kartach jak w Pucharze Polski, od najciekawszych, ze stronami. --}}
@php
    $fAll = $this->friendlyMatches;
    $fMineList = $fAll->filter(fn ($f) => $fMe !== null && in_array($fMe, [(int) $f->challenger_id, (int) $f->opponent_id], true))->values();
    $fOthers = $fAll->reject(fn ($f) => $fMe !== null && in_array($fMe, [(int) $f->challenger_id, (int) $f->opponent_id], true))->values();
    // Ile meczów innych graczy widać naraz obok tabeli (16.12.2026: 9, panel ma miejsce na wysokość tabeli).
    $fVisible = 9;
    $fPerPage = 24;
    $fPages = max(1, (int) ceil($fAll->count() / $fPerPage));
@endphp
<div x-data="{ fTab: 'table', fPage: 1 }" class="space-y-4">
<div class="flex gap-1 rounded-2xl bg-ui-raised p-1" role="tablist">
    <button type="button" role="tab" @click="fTab = 'table'" :class="fTab === 'table' ? 'bg-ui-surface shadow' : 'text-ui-muted hover:text-ui-ink'"
        class="inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-bold transition">{{ __('Table') }}</button>
    <button type="button" role="tab" @click="fTab = 'matches'" :class="fTab === 'matches' ? 'bg-ui-surface shadow' : 'text-ui-muted hover:text-ui-ink'"
        class="inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-bold transition">{{ __('Matches') }}
        @if ($fAll->isNotEmpty())<span class="rounded-full bg-ui-raised px-1.5 text-[11px] tabular-nums">{{ $fAll->count() }}</span>@endif
    </button>
</div>
<div x-show="fTab === 'table'" class="grid grid-cols-[minmax(0,1fr)] gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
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
                        {{-- Miejsce, herb i nazwa stoją w miejscu przy przewijaniu w bok (24.12.2026); wąska kolumna miejsca, „#” nad numerami --}}
                        <th class="pin-cell pin-comp sticky start-0 z-10 w-10 min-w-10 max-w-10 py-1.5 ps-2 pe-1 text-right"><span class="inline-block w-7 text-right">#</span></th>
                        <th class="pin-cell pin-comp award-sticky sticky start-10 z-10 px-2 py-1.5 text-left max-md:w-40 max-md:min-w-40 max-md:max-w-40">{{ __('Team') }}</th>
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
                            @php $pinTone = $row['user']->id === $fMe ? 'pin-hl' : ''; @endphp
                            <td class="{{ $fLeader ? 'shadow-[inset_4px_0_0_#fbbf24]' : '' }} pin-cell {{ $pinTone }} sticky start-0 z-10 w-10 min-w-10 max-w-10 py-1.5 ps-2 pe-1 text-right tabular-nums text-ui-muted"><span class="inline-block w-7 text-right">{{ $index + 1 }}.</span></td>
                            <td class="pin-cell {{ $pinTone }} award-sticky sticky start-10 z-10 max-w-56 px-2 py-1.5 max-md:w-40 max-md:min-w-40 max-md:max-w-40">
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

        {{-- Umów sparing (16.12.2026): na górze panelu, mieniący się przycisk w akcencie barw sparingów --}}
        @auth
            <a href="{{ route('friendlies') }}" wire:navigate
                class="ui-shimmer group mb-1 flex items-center justify-center gap-2 rounded-xl px-4 py-2.5 text-sm font-extrabold uppercase tracking-wide shadow-lg transition hover:-translate-y-0.5"
                style="background: var(--c-accent); color: var(--c-bg1);">
                <x-ui.icon name="hand-raised" variant="mini" class="size-5" />
                {{ __('Arrange a friendly') }}
                <x-ui.icon name="arrow-right" variant="mini" class="size-4 transition group-hover:translate-x-0.5" />
            </a>
        @endauth

        @if ($fAll->isEmpty())
            <div class="px-1 text-sm opacity-80">{{ __('No friendlies in this matchday.') }}</div>
            @php $fNext = $this->friendlyNextRound(); @endphp
            @if ($fNext !== null && $fNext !== $round)
                <button type="button" wire:click="goToRound({{ $fNext }})" class="px-1 text-left text-sm font-semibold underline-offset-2 hover:underline">{{ __('Arranged friendlies: matchday :number →', ['number' => $fNext]) }}</button>
            @endif
        @endif
        {{-- Mecze zalogowanego gracza na stałe na górze --}}
        @foreach ($fMineList as $friendly)
            @include('partials.friendly-match-row', ['friendly' => $friendly, 'mine' => true])
        @endforeach
        {{-- Pozostałe: widać kilka, co 4 s przesuwają się o jeden (pauza po najechaniu), więc po chwili pokażą się wszystkie --}}
        @if ($fOthers->isNotEmpty())
            <div class="flex flex-col gap-1.5"
                @if ($fOthers->count() > $fVisible) x-data="{ start: 0, n: {{ $fOthers->count() }}, paused: false, slot(i) { return (i - this.start + this.n) % this.n } }"
                    x-init="setInterval(() => { if (! paused && ! document.hidden) start = (start + 1) % n }, 4000)"
                    @mouseenter="paused = true" @mouseleave="paused = false" @endif>
                @foreach ($fOthers as $friendly)
                    <div @if ($fOthers->count() > $fVisible) x-show="slot({{ $loop->index }}) < {{ $fVisible }}" :style="{ order: slot({{ $loop->index }}) }"
                        x-transition:enter="transition duration-500" x-transition:enter-start="opacity-0 translate-y-1" @endif>
                        @include('partials.friendly-match-row', ['friendly' => $friendly, 'mine' => false])
                    </div>
                @endforeach
            </div>
            @if ($fAll->count() > $fVisible)
                <button type="button" @click="fTab = 'matches'; fPage = 1" class="comp-accent mt-1 px-1 text-left text-xs font-bold hover:underline">{{ __('All matches') }} ({{ $fAll->count() }}) →</button>
            @endif
        @endif

    </section>
</div>

{{-- ============ Wszystkie sparingi kolejki: karty jak w Pucharze Polski, od najciekawszych, ze stronami ============ --}}
<section x-show="fTab === 'matches'" x-cloak data-share-target class="space-y-3 rounded-2xl border border-ui-line bg-ui-surface p-4 shadow-sm">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <x-ui.heading>{{ __('Matchday :number', ['number' => $round]) }} · {{ __('Friendly matches') }}</x-ui.heading>
        <div class="flex items-center gap-2">
            <x-ui.text class="text-xs tabular-nums">{{ trans_choice(':count match|:count matches', $fAll->count(), ['count' => $fAll->count()]) }}</x-ui.text>
            <x-share-image :title="__('Matchday :number', ['number' => $round]).' · '.__('Friendly matches')" class="text-ui-muted" />
        </div>
    </div>
    @if ($fAll->isEmpty())
        <x-ui.text>{{ __('No friendlies in this matchday.') }}</x-ui.text>
        @php $fNext = $this->friendlyNextRound(); @endphp
        @if ($fNext !== null && $fNext !== $round)
            <x-ui.button size="sm" wire:click="goToRound({{ $fNext }})">{{ __('Arranged friendlies: matchday :number →', ['number' => $fNext]) }}</x-ui.button>
        @endif
    @else
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($fAll as $friendly)
                @php
                    $fIsMine = $fMe !== null && in_array($fMe, [(int) $friendly->challenger_id, (int) $friendly->opponent_id], true);
                @endphp
                <div x-show="fPage === {{ intdiv($loop->index, $fPerPage) + 1 }}" wire:key="fcard-{{ $friendly->id }}">
                    @include('partials.friendly-match-card', ['friendly' => $friendly, 'mine' => $fIsMine])
                </div>
            @endforeach
        </div>
        @if ($fPages > 1)
            <div class="flex items-center justify-between gap-2 pt-1">
                <x-ui.btn size="sm" variant="ghost" icon="chevron-left" @click="fPage = Math.max(1, fPage - 1)" x-bind:disabled="fPage === 1" />
                <x-ui.text class="text-xs tabular-nums">{{ __('Page') }} <span x-text="fPage"></span> / {{ $fPages }}</x-ui.text>
                <x-ui.btn size="sm" variant="ghost" icon="chevron-right" @click="fPage = Math.min({{ $fPages }}, fPage + 1)" x-bind:disabled="fPage === {{ $fPages }}" />
            </div>
        @endif
        <p class="text-xs italic text-ui-muted">{{ __('From the most interesting: the lower the sum of both teams\' numbers on the season list (current results), the higher the match. The number is shown next to the team.') }}</p>
    @endif
</section>
</div>
