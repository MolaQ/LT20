{{--
    Statystyki pod tabelą i wynikami na /results (App\Support\ResultsStats, 07.12.2026): przełącznik oglądany sezon
    (do wybranej kolejki) albo wszystkie zakończone sezony. Każdy blok w barwach rozgrywek: najlepsza trójka
    (złota, srebrna, brązowa cyfra) i zespół zalogowanego gracza z miejscem, gdy jest niżej. Na telefonie bloki
    jeden pod drugim, od tabletu dwa, na dużym ekranie trzy w rzędzie. Całość można udostępnić jako obrazek.
    Parametry: $colorKey (CompetitionColors), $round (wybrana kolejka).
--}}
@php
    $statsSeason = $this->seasonStats;
    $statsAll = $this->allStats;
    $statsName = $this->competition->name ?: $this->competition->type->label();
    $statsStyle = \App\Support\CompetitionColors::style($colorKey);
    $rankColors = ['#f0c45a', '#dfe6f3', '#e3a77a'];
@endphp
@if ($statsSeason !== [] || $statsAll !== [])
    <section data-share-target data-share-size="1080" x-data="{ view: '{{ $statsSeason !== [] ? 'season' : 'all' }}' }"
        class="overflow-hidden rounded-2xl p-1 shadow-md" wire:key="results-stats-{{ $this->competition->id }}-{{ $round }}"
        style="{{ $statsStyle }} background-image: repeating-linear-gradient(115deg, rgb(255 255 255 / 0.05) 0 14px, transparent 14px 28px), linear-gradient(140deg, var(--c-bg1), var(--c-bg2)); color: var(--c-ink); border: 2px solid var(--c-accent);">
        <header class="flex flex-wrap items-center gap-3 px-3 pb-2 pt-2">
            <div class="min-w-0 flex-1">
                <h3 class="font-display text-base font-bold leading-tight">{{ __('Statistics') }} · {{ $statsName }}</h3>
                <p class="text-[11px] uppercase tracking-wider opacity-80">
                    <span x-show="view === 'season'">{{ $this->season?->title }} · {{ $this->hasTable ? __('After matchday :number', ['number' => max(1, $round)]) : $this->competition->type->stageLabel(max(1, $round)) }}</span>
                    <span x-show="view === 'all'" x-cloak>{{ __('All finished seasons') }}</span>
                </p>
            </div>
            @if ($statsSeason !== [] && $statsAll !== [])
                <div class="flex shrink-0 gap-1 rounded-full bg-black/20 p-1 text-xs font-bold" role="group" aria-label="{{ __('Range') }}" data-share-hide>
                    <button type="button" @click="view = 'season'" :class="view === 'season' ? 'comp-badge shadow' : 'opacity-80 hover:opacity-100'" class="rounded-full px-3 py-1 transition">{{ __('This season') }}</button>
                    <button type="button" @click="view = 'all'" :class="view === 'all' ? 'comp-badge shadow' : 'opacity-80 hover:opacity-100'" class="rounded-full px-3 py-1 transition">{{ __('All seasons') }}</button>
                </div>
            @endif
            <x-share-image :title="__('Statistics') . ' · ' . $statsName" />
        </header>

        @foreach (['season' => $statsSeason, 'all' => $statsAll] as $view => $blocks)
            @if ($blocks !== [])
                <div x-show="view === '{{ $view }}'" @if ($view === 'all' && $statsSeason !== []) x-cloak @endif
                    class="grid gap-2 p-1 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($blocks as $block)
                        <div class="overflow-hidden rounded-xl bg-ui-surface text-ui-ink shadow-sm" wire:key="stat-{{ $view }}-{{ $loop->index }}">
                            <div class="flex min-h-12 items-center gap-2 px-3 py-2 text-xs font-bold uppercase tracking-wider"
                                style="background: linear-gradient(90deg, var(--c-bg1), var(--c-bg2)); color: var(--c-ink); box-shadow: inset 0 -2px 0 var(--c-accent);">
                                <x-ui.icon :name="$block['icon']" variant="micro" />
                                <span class="leading-snug">{{ $block['title'] }}</span>
                            </div>
                            <ol class="divide-y divide-ui-line">
                                @foreach ($block['rows'] as $row)
                                    <li class="{{ $row['mine'] ? 'bg-amber-50 dark:bg-amber-500/10' : '' }} flex items-center gap-3 px-3 py-2">
                                        <span class="pg-poster w-5 shrink-0 text-center text-xl leading-none"
                                            style="color: {{ $rankColors[$row['rank'] - 1] ?? 'inherit' }}; -webkit-text-stroke: 0.6px rgb(0 0 0 / 0.35);">{{ $row['rank'] }}</span>
                                        @if (isset($row['pair']))
                                            {{-- Najwyższe zwycięstwa: zwycięzca nad pokonanym, każdy w swojej linii z herbem --}}
                                            <span class="flex min-w-0 flex-1 flex-col gap-1 text-sm">
                                                @foreach ($row['pair'] as $side)
                                                    <span class="{{ $loop->first ? 'font-semibold' : 'text-ui-muted' }} flex min-w-0 items-center gap-2">
                                                        @if ($side['crest'])
                                                            <x-crest :spec="$side['crest']" :size="18" />
                                                        @endif
                                                        <span class="{{ $side['bot'] ? 'italic' : '' }} truncate">{{ $side['name'] }}</span>
                                                    </span>
                                                @endforeach
                                            </span>
                                        @else
                                            {{-- Herb drużyny (App\Support\Crests) --}}
                                            @foreach ($row['crests'] ?? [] as $crestSpec)
                                                <x-crest :spec="$crestSpec" :size="20" class="-me-1.5" />
                                            @endforeach
                                            <span class="{{ $row['bot'] ? 'italic' : '' }} {{ $row['rank'] === 1 ? 'font-bold' : '' }} min-w-0 flex-1 truncate text-sm">{{ $row['name'] }}</span>
                                        @endif
                                        <span class="pg-poster shrink-0 text-lg tabular-nums">{{ $row['value'] }}</span>
                                    </li>
                                @endforeach
                                @if ($block['me'])
                                    <li class="flex items-center gap-3 bg-amber-50 px-3 py-2 dark:bg-amber-500/10">
                                        <span class="w-5 shrink-0 text-center text-xs font-bold tabular-nums text-ui-muted">{{ $block['me']['rank'] }}.</span>
                                        @foreach ($block['me']['crests'] ?? [] as $crestSpec)
                                            <x-crest :spec="$crestSpec" :size="20" class="-me-1.5" />
                                        @endforeach
                                        <span class="min-w-0 flex-1 truncate text-sm font-semibold">{{ __('You') }} · {{ $block['me']['name'] }}</span>
                                        <span class="pg-poster shrink-0 text-lg tabular-nums">{{ $block['me']['value'] }}</span>
                                    </li>
                                @endif
                            </ol>
                        </div>
                    @endforeach
                </div>
            @endif
        @endforeach
    </section>
@endif
