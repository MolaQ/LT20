{{--
    Zakładka „Nagrody” na stronie drużyny: miejsce w wyścigu o każdą nagrodę indywidualną i króla strzelców ligi,
    oraz w tabeli Meczów Towarzyskich (Król Sparingów), z sąsiadami w tabeli (Support\AwardRace::around) i herbami drużyn jak na /nagrody. Pełne tabele na /nagrody.
    Zmienne: $race (team-profile awardRace), $teamName, $mine (własna drużyna).
--}}
@if ($race === [])
    <x-ui.card>
        <x-ui.text>{{ __('The race for the awards starts after the first settled matchday of the season.') }}</x-ui.text>
    </x-ui.card>
@else
    @php
        $awardIcons = \App\Support\HallOfFame::iconUrls();
    @endphp
    <section data-share-target class="space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <x-ui.text class="text-sm">{{ __(':team in the race for the individual awards of the season: its place and the teams around it.', ['team' => $teamName]) }}</x-ui.text>
        <a href="{{ route('awards') }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-bold text-club hover:underline">
            {{ __('Full tables') }} <x-ui.icon name="arrow-right" variant="micro" />
        </a>
        <x-share-image :title="__('Race for the awards')" class="text-ui-muted" />
    </div>
    <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
        @foreach ($race as $key => $block)
            <a href="{{ $block['url'] ?? route('awards', $key === 'mvp' ? [] : ['award_slug' => str_replace('_', '-', $key)]) }}" wire:navigate wire:key="race-{{ $key }}"
                class="group overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm transition hover:border-club/40">
                <div class="flex items-center gap-2 bg-gradient-to-r {{ $block['grad'] }} px-4 py-2.5 text-white">
                    {{-- Trofeum nagrody zamiast ikonki (11.12.2026), bez grafiki trofeum ikonka --}}
                    @if (isset($awardIcons[$block['trophy'] ?? $key]))
                        <img loading="lazy" decoding="async" src="{{ $awardIcons[$block['trophy'] ?? $key] }}" alt="{{ __('Trophy') }}" class="-my-1.5 size-9 shrink-0 object-contain drop-shadow">
                    @else
                        <x-ui.icon :name="$block['icon']" variant="mini" />
                    @endif
                    <span class="min-w-0 flex-1 truncate text-sm font-bold">{{ $block['label'] }}</span>
                    <span class="shrink-0 rounded-full bg-white/20 px-2 py-0.5 text-xs font-black">{{ $block['rank'] !== null ? __(':place. place', ['place' => $block['rank']]) : __('No friendlies') }}</span>
                </div>
                <ol class="divide-y divide-ui-line text-sm">
                    @forelse ($block['rows'] as $row)
                        @php
                            $own = $block['rank'] !== null && $row['rank'] === $block['rank'];
                        @endphp
                        <li class="{{ $own ? 'bg-amber-50 font-bold shadow-[inset_4px_0_0_#f59e0b] dark:bg-amber-500/10' : '' }} flex items-center gap-3 px-4 py-1.5">
                            <span class="{{ $row['rank'] <= 3 ? 'text-amber-600 dark:text-amber-300' : 'text-ui-muted' }} w-7 text-right text-xs font-black tabular-nums">{{ $row['rank'] }}.</span>
                            <x-crest :user-id="$row['user_id'] ?? null" :bot="$row['bot'] ?? false" :size="18" />
                            <span class="{{ $row['bot'] ? 'italic' : '' }} min-w-0 flex-1 truncate">{{ $row['name'] }}</span>
                            <span class="tabular-nums">{{ \App\Support\AwardRace::show($key, $row['value']) }}</span>
                        </li>
                    @empty
                        <li class="px-4 py-3 text-xs text-ui-muted">{{ __('Nobody has played a friendly this season yet.') }}</li>
                    @endforelse
                </ol>
                @if ($block['leader'] !== null && ($block['rows'][0]['rank'] ?? 1) > 1)
                    <div class="border-t border-ui-line px-4 py-1.5 text-xs text-ui-muted">{{ __('Leader: :team, :value', ['team' => $block['leader']['name'], 'value' => \App\Support\AwardRace::show($key, $block['leader']['value'])]) }}</div>
                @endif
            </a>
        @endforeach
    </div>
    </section>
@endif
