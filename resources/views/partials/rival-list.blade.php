{{--
    Lista rywali z bilansem bezpośrednim (Moje skalpy i Czarna lista na /tips, PlayerStats::scalps), 16.10.2026:
    baner z podsumowaniem (rywale, bilans łączny, mecze), podium pierwszej trójki w stylu Hall of Fame,
    dalej sortowalna tabela wszystkich rywali (od 16.12.2026, wcześniej siatka kart). Wyszukiwarka nad podium w Alpine (od 2 liter, zespół albo gracz, przeszukuje wszystkich i chowa podium),
    najpierw 24 karty, reszta po „Pokaż wszystkie”. Tylko gracze (bez botów i zbanowanych).
    Zmienne: $rivals, $title, $subtitle, $icon, $tone ('scalps' albo 'blacklist').
--}}
@php
    $limit = 24;
    $won = array_sum(array_column($rivals, 'won'));
    $drawn = array_sum(array_column($rivals, 'drawn'));
    $lost = array_sum(array_column($rivals, 'lost'));
    $games = max(1, $won + $drawn + $lost);
    $podium = array_slice($rivals, 0, 3);
    $rest = count($rivals) > 3 ? $rivals : [];
    $medal = [
        0 => ['ring' => 'ring-amber-400', 'badge' => 'bg-amber-100 text-amber-900 dark:bg-amber-500/20 dark:text-amber-200', 'order' => 'sm:order-2 sm:-translate-y-3'],
        1 => ['ring' => 'ring-zinc-300', 'badge' => 'bg-zinc-300 text-zinc-800', 'order' => 'sm:order-1'],
        2 => ['ring' => 'ring-orange-300', 'badge' => 'bg-orange-300 text-orange-950', 'order' => 'sm:order-3'],
    ];
    // Czarna lista: wyróżniona liczba porażek, skalpy: liczba wygranych.
    $key = $tone === 'blacklist' ? 'lost' : 'won';
@endphp
<div class="flex flex-col gap-6" x-data="{ q: '', all: false, match(name) { return this.q.length < 2 || name.toLowerCase().includes(this.q.toLowerCase()) } }">
    {{-- Podsumowanie --}}
    <div class="lech-banner relative overflow-hidden rounded-2xl p-5 text-white shadow-lg">
        <x-ui.icon :name="$icon" class="pointer-events-none absolute -right-4 -top-4 size-36 text-white/5" />
        <div class="relative flex flex-wrap items-center justify-between gap-4">
            <div class="min-w-0 max-w-xl">
                <div class="flex items-center gap-2 text-lg font-bold"><x-ui.icon :name="$icon" variant="mini" />{{ $title }}</div>
                <p class="mt-1 text-sm text-white/75">{{ $subtitle }}</p>
            </div>
            {{-- Na telefonie kafelki dzielą szerokość banera po równo, a dłuższy bilans dostaje mniejszą czcionkę (29.12.2026, 11–3–0 wychodził poza kafelek) --}}
            @php $record = $won.'–'.$drawn.'–'.$lost; @endphp
            <div class="grid w-full grid-cols-3 gap-2 text-center sm:w-auto">
                <div class="min-w-0 rounded-xl bg-white/10 px-1 py-2 sm:px-4">
                    <div class="text-2xl font-black tabular-nums">{{ count($rivals) }}</div>
                    <div class="text-[11px] font-semibold uppercase tracking-wider opacity-75">{{ __('Rivals') }}</div>
                </div>
                <div class="min-w-0 rounded-xl bg-white/10 px-1 py-2 sm:px-4">
                    <div class="text-2xl font-black tabular-nums">{{ $won + $drawn + $lost }}</div>
                    <div class="text-[11px] font-semibold uppercase tracking-wider opacity-75">{{ __('Matches') }}</div>
                </div>
                <div class="min-w-0 rounded-xl bg-white/10 px-1 py-2 sm:px-4">
                    <div @class(['whitespace-nowrap font-black tabular-nums sm:text-2xl', 'text-xl' => mb_strlen($record) <= 6, 'text-lg' => mb_strlen($record) === 7, 'text-base' => mb_strlen($record) > 7])>{{ $record }}</div>
                    <div class="text-[11px] font-semibold uppercase tracking-wider opacity-75">{{ __('W–D–L') }}</div>
                </div>
            </div>
        </div>
        <div class="relative mt-4 flex h-2 overflow-hidden rounded-full bg-white/10">
            <span class="bg-green-400" style="width: {{ $won / $games * 100 }}%"></span>
            <span class="bg-white/40" style="width: {{ $drawn / $games * 100 }}%"></span>
            <span class="bg-red-400" style="width: {{ $lost / $games * 100 }}%"></span>
        </div>
    </div>

    {{-- Wyszukiwarka: od 2 liter przeszukuje wszystkich (także podium, które wtedy się chowa) --}}
    @if (count($rivals) > 3)
        <div class="rounded-2xl border border-ui-line bg-ui-surface p-3">
            <x-ui.input x-model="q" icon="magnifying-glass" :placeholder="__('Search team or player (min. 2 letters)')" />
        </div>
    @endif

    {{-- Podium --}}
    <div class="grid gap-3 pt-3 sm:grid-cols-3 sm:items-end" x-show="q.length < 2">
        @foreach ($podium as $i => $rival)
            @php
                $m = $medal[$i];
                $g = max(1, $rival['won'] + $rival['drawn'] + $rival['lost']);
            @endphp
            <a href="{{ $rival['url'] }}" wire:navigate wire:key="{{ $tone }}-podium-{{ $i }}"
                class="{{ $m['order'] }} lech-banner group relative overflow-hidden rounded-2xl p-4 text-white shadow-lg ring-2 {{ $m['ring'] }} transition hover:-translate-y-1">
                <span class="pointer-events-none absolute -right-2 -top-6 text-[7rem] font-black leading-none text-white/10">{{ $i + 1 }}</span>
                <x-crest :user-id="$rival['id'] ?? null" :size="88" class="pointer-events-none absolute -bottom-6 right-16 opacity-20" />
                <div class="relative flex items-center gap-3">
                    <span class="{{ $m['badge'] }} grid size-10 shrink-0 place-items-center rounded-full text-lg font-black shadow">{{ $i + 1 }}</span>
                    <div class="min-w-0">
                        <div class="truncate text-lg font-bold group-hover:underline">{{ $rival['name'] }}</div>
                        <div class="truncate text-xs text-white/70">{{ $rival['owner'] }}</div>
                    </div>
                </div>
                <div class="relative mt-3 flex items-end justify-between gap-2">
                    <div>
                        <div class="whitespace-nowrap text-2xl font-black tabular-nums">{{ $rival['won'] }}–{{ $rival['drawn'] }}–{{ $rival['lost'] }}</div>
                        <div class="text-[11px] font-semibold uppercase tracking-wider text-white/70">{{ __('W–D–L') }}</div>
                    </div>
                    <div class="text-right">
                        <div class="whitespace-nowrap text-lg font-bold tabular-nums">{{ \App\Support\HallOfFame::format($rival['hof']) }}</div>
                        <div class="text-[11px] font-semibold uppercase tracking-wider text-white/70">{{ __('Hall of Fame') }}</div>
                    </div>
                </div>
                <div class="relative mt-2 flex h-1.5 overflow-hidden rounded-full bg-white/10">
                    <span class="bg-green-400" style="width: {{ $rival['won'] / $g * 100 }}%"></span>
                    <span class="bg-white/40" style="width: {{ $rival['drawn'] / $g * 100 }}%"></span>
                    <span class="bg-red-400" style="width: {{ $rival['lost'] / $g * 100 }}%"></span>
                </div>
            </a>
        @endforeach
    </div>

    @if ($rest !== [])
        {{-- Wszyscy rywale (16.12.2026): sortowalna tabela ze szczegółami (Alpine przestawia wiersze), herb rywala przy nazwie, na podium delikatny herb w tle.
             Najpierw 24 wiersze w bieżącym porządku, reszta po „Pokaż wszystkie”; wyszukiwarka przeszukuje wszystkich. --}}
        <x-lech-panel :title="__('All rivals')" :subtitle="__('Click a column to sort.')" icon="users" flush>
            <div x-data="{
                    sort: 'pos', dir: 1, order: @js(array_keys($rivals)),
                    sortBy(key) {
                        if (this.sort === key) { this.dir = -this.dir } else { this.sort = key; this.dir = ['pos', 'name'].includes(key) ? 1 : -1 }
                        const body = this.$refs.body, attr = 'data-' + key, dir = this.dir;
                        const rows = [...body.children].sort((a, b) => {
                            const x = a.getAttribute(attr), y = b.getAttribute(attr);
                            const cmp = key === 'name' ? x.localeCompare(y, 'pl') : parseFloat(x) - parseFloat(y);
                            return cmp * dir || parseFloat(a.dataset.pos) - parseFloat(b.dataset.pos);
                        });
                        rows.forEach(row => body.appendChild(row));
                        this.order = rows.map(row => parseInt(row.dataset.pos) - 1);
                    },
                    shown(i, name) { return q.length >= 2 ? match(name) : (all || this.order.indexOf(i) < {{ $limit }}) },
                }">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm sm:min-w-[36rem]">
                        <thead class="bg-zinc-50 text-[11px] font-bold uppercase tracking-wider text-ui-muted dark:bg-white/5">
                            <tr>
                                @foreach (['pos' => ['#', '#', 'text-center'], 'name' => [__('Team'), __('Team'), 'text-left'], 'games' => [__('Matches'), __('Matches'), 'hidden sm:table-cell text-right'], 'won' => [__('W'), __('Won'), 'text-right'], 'drawn' => [__('D'), __('Drawn'), 'hidden sm:table-cell text-right'], 'lost' => [__('L'), __('Lost'), 'text-right'], 'goals' => [__('Goals'), __('Goal difference'), 'text-right'], 'diff' => ['+/−', __('Balance'), 'text-right pe-3 sm:pe-2'], 'rate' => [__('Win %'), __('Win %'), 'hidden sm:table-cell text-right'], 'hof' => [__('HoF'), __('Hall of Fame'), 'hidden sm:table-cell text-right pe-3 sm:pe-4']] as $sortKey => [$short, $long, $align])
                                    {{-- Miejsce i drużyna stoją w miejscu przy przewijaniu w bok (24.12.2026) --}}
                                    @php $pinned = in_array($sortKey, ['pos', 'name'], true); @endphp
                                    <th @class([
                                        $align, 'whitespace-nowrap py-2',
                                        'pin-cell award-head sticky start-0 z-10 w-12 min-w-12 max-w-12 ps-3 pe-1' => $sortKey === 'pos',
                                        'pin-cell award-head award-sticky sticky start-12 z-10 px-1.5' => $sortKey === 'name',
                                        'px-1.5' => ! $pinned,
                                    ]) title="{{ $long }}" x-bind:class="sort === '{{ $sortKey }}' && '{{ $pinned ? 'pin-sorted' : 'bg-club/[0.07]' }}'">
                                        <button type="button" x-on:click="sortBy('{{ $sortKey }}')" class="inline-flex items-center gap-1 uppercase hover:text-club" x-bind:class="sort === '{{ $sortKey }}' && 'text-club'">
                                            {{ $short }}<span x-show="sort === '{{ $sortKey }}'" x-cloak x-text="dir > 0 ? '▲' : '▼'" class="text-[11px]"></span>
                                        </button>
                                    </th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody x-ref="body" class="divide-y divide-ui-line">
                            @foreach ($rivals as $i => $rival)
                                @php
                                    $g = max(1, $rival['won'] + $rival['drawn'] + $rival['lost']);
                                    $diff = $rival['won'] - $rival['lost'];
                                    $rate = round($rival['won'] / $g * 100);
                                @endphp
                                <tr wire:key="{{ $tone }}-row-{{ $i }}" x-show="shown({{ $i }}, @js($rival['name'].' '.$rival['owner']))" @if ($i >= $limit) x-cloak @endif
                                    data-pos="{{ $i + 1 }}" data-name="{{ $rival['name'] }}" data-games="{{ $g }}" data-won="{{ $rival['won'] }}" data-drawn="{{ $rival['drawn'] }}"
                                    data-lost="{{ $rival['lost'] }}" data-diff="{{ $diff }}" data-goals="{{ ($rival['for'] ?? 0) - ($rival['against'] ?? 0) }}" data-rate="{{ $rate }}" data-hof="{{ $rival['hof'] }}"
                                    class="group relative transition hover:bg-zinc-50 dark:hover:bg-white/5">
                                    <td class="pin-cell sticky start-0 z-10 w-12 min-w-12 max-w-12 py-2.5 ps-3 pe-1 text-center">
                                        <span class="relative grid size-8 place-items-center rounded-full bg-lech-50 text-xs font-black tabular-nums text-club dark:bg-white/10">{{ $i + 1 }}</span>
                                    </td>
                                    <td class="pin-cell award-sticky sticky start-12 z-10 w-full max-w-0 px-1.5 py-2.5 sm:px-2 max-md:min-w-40">
                                        <a href="{{ $rival['url'] }}" wire:navigate class="flex min-w-0 items-center gap-2.5">
                                            <x-crest :user-id="$rival['id'] ?? null" :size="28" />
                                            <span class="min-w-0">
                                                <span class="block truncate font-semibold group-hover:text-lech-700 group-hover:underline dark:group-hover:text-lech-300">{{ $rival['name'] }}</span>
                                                <span class="block truncate text-xs text-ui-muted">{{ $rival['owner'] }}</span>
                                            </span>
                                        </a>
                                        <div class="mt-1 flex h-1 max-w-48 overflow-hidden rounded-full bg-ui-raised">
                                            <span class="bg-green-500" style="width: {{ $rival['won'] / $g * 100 }}%"></span>
                                            <span class="bg-zinc-300 dark:bg-zinc-500" style="width: {{ $rival['drawn'] / $g * 100 }}%"></span>
                                            <span class="bg-red-500" style="width: {{ $rival['lost'] / $g * 100 }}%"></span>
                                        </div>
                                    </td>
                                    <td class="hidden px-1.5 py-2.5 sm:px-2 text-right tabular-nums sm:table-cell">{{ $g }}</td>
                                    <td class="px-1.5 py-2.5 sm:px-2 text-right font-bold tabular-nums {{ $key === 'won' ? 'text-green-600 dark:text-green-400' : 'text-ui-muted' }}">{{ $rival['won'] }}</td>
                                    <td class="hidden px-1.5 py-2.5 sm:px-2 text-right tabular-nums text-ui-muted sm:table-cell">{{ $rival['drawn'] }}</td>
                                    <td class="px-1.5 py-2.5 sm:px-2 text-right font-bold tabular-nums {{ $key === 'lost' ? 'text-red-600 dark:text-red-400' : 'text-ui-muted' }}">{{ $rival['lost'] }}</td>
                                    <td class="whitespace-nowrap px-1.5 py-2.5 sm:px-2 text-right tabular-nums">{{ $rival['for'] ?? 0 }}:{{ $rival['against'] ?? 0 }}</td>
                                    <td class="py-2.5 ps-1.5 pe-3 sm:px-2 text-right font-black tabular-nums {{ $diff > 0 ? 'text-green-600 dark:text-green-400' : ($diff < 0 ? 'text-red-600 dark:text-red-400' : 'text-ui-muted') }}">{{ $diff > 0 ? '+' : ($diff < 0 ? '−' : '') }}{{ abs($diff) }}</td>
                                    <td class="hidden px-1.5 py-2.5 sm:px-2 text-right tabular-nums sm:table-cell">{{ $rate }}%</td>
                                    <td class="hidden py-2.5 pe-3 ps-1.5 sm:table-cell sm:pe-4 text-right tabular-nums">{{ \App\Support\HallOfFame::format($rival['hof']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if (count($rivals) > $limit)
                    <div class="border-t border-ui-line p-3 text-center" x-show="q.length < 2">
                        <x-ui.btn size="sm" variant="ghost" x-on:click="all = ! all">
                            <span x-show="! all">{{ __('Show all (:count)', ['count' => count($rivals)]) }}</span>
                            <span x-show="all" x-cloak>{{ __('Show less') }}</span>
                        </x-ui.btn>
                    </div>
                @endif
            </div>
        </x-lech-panel>
    @endif
</div>
