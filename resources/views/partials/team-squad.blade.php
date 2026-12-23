{{--
    Kadra drużyny na stronie zespołu (zakładka „Kadra”, 17.11.2026). Dane z Support\TeamSquad::for, sumy liczy Alpine w przeglądarce.
    Sezony: „Wszystkie” stoi na stałe, obok sezony od bieżącego wstecz (przewijane palcem albo strzałkami). Rozgrywki: tylko te,
    w których drużyna grała w wybranym sezonie (w „Wszystkie” ligi razem jako „Liga”), w barwach systemu. Do tego filtr pozycji,
    sortowanie kliknięciem w nagłówek i rozwinięcie zawodnika (sezony i rozgrywki). Niewystawieni zawodnicy są wyszarzeni.
    Zmienne: $squad (TeamSquad::for), $teamName.
--}}
@php
    $styles = collect(\App\Support\CompetitionColors::order())->mapWithKeys(fn ($key) => [$key => \App\Support\CompetitionColors::style($key)])->all();
    $posTone = \App\Enums\PlayerPosition::tones();
    $positions = ['all' => __('Everyone')] + collect(\App\Enums\PlayerPosition::cases())->mapWithKeys(fn ($pos) => [$pos->value => $pos->label()])->all();
    // Kolumny tabeli: klucz => [skrót, opis]; czyste konta i obrona tylko bramkarzom i obrońcom.
    $cols = [
        'fielded' => [__('Fielded'), __('Matchdays in the line-up')],
        'goals' => ['G', __('Goals')],
        'assists' => ['A', __('Assists')],
        'clean_sheets' => [__('CS'), __('Clean sheets')],
        'attack' => [__('Att.'), __('Attack points')],
        'defense' => [__('Def.'), __('Defence points')],
        'cards' => [__('Cards'), __('Yellow and red cards')],
    ];
    $current = collect($squad['seasons'])->firstWhere('current', true)['id'] ?? ($squad['seasons'][0]['id'] ?? 'all');
@endphp
<div class="space-y-4" x-data="{
        data: @js($squad),
        styles: @js($styles),
        tone: @js($posTone),
        season: @js($current),
        set: 'all',
        pos: 'all',
        sort: 'experience',
        dir: -1,
        open: null,
        sums: ['fielded', 'goals', 'assists', 'clean_sheets', 'attack', 'defense', 'yellow', 'red', 'experience'],
        get comps() { return this.season === 'all' ? this.data.all : (this.data.comps[this.season] || {}) },
        pickSeason(id) { this.season = id; if (this.set !== 'all' && ! this.comps[this.set]) this.set = 'all'; this.open = null },
        rowsIn() { return this.data.rows.filter(r => (this.season === 'all' || r[1] === this.season) && (this.set === 'all' || r[2] === this.set)) },
        empty() { return Object.fromEntries(this.sums.map(k => [k, 0])) },
        add(target, r) { this.sums.forEach((k, i) => target[k] += r[i + 3]); return target },
        get totals() {
            const out = {};
            this.rowsIn().forEach(r => this.add(out[r[0]] ??= this.empty(), r));
            return out;
        },
        get list() {
            const totals = this.totals, d = this.dir, key = this.sort;
            const value = p => key === 'name' ? p.name : key === 'number' ? (p.number ?? 999) : key === 'form' ? p.form
                : key === 'cards' ? p.s.yellow + 3 * p.s.red : (this.sheets(p) || ! ['clean_sheets', 'defense'].includes(key) ? p.s[key] : -1);
            return this.data.players
                .filter(p => this.pos === 'all' || p.pos === this.pos)
                .map(p => ({ ...p, s: totals[p.id] ?? this.empty(), idle: ! totals[p.id] }))
                .sort((a, b) => {
                    const x = value(a), y = value(b);
                    const cmp = typeof x === 'string' ? x.localeCompare(y, 'pl') : x - y;
                    return cmp * d || b.s.experience - a.s.experience || a.posRank - b.posRank || (a.number ?? 999) - (b.number ?? 999);
                });
        },
        get tiles() {
            const t = this.empty(); let best = null;
            Object.entries(this.totals).forEach(([id, s]) => {
                this.sums.forEach(k => t[k] += s[k]);
                if (! best || s.experience > best.s.experience) best = { id: +id, s };
            });
            const player = best ? this.data.players.find(p => p.id === best.id) : null;
            return { ...t, comps: new Set(this.rowsIn().map(r => r[2])).size, best: player ? player.name + ' ' + this.exp(best.s.experience) : null };
        },
        get top() {
            return this.data.players
                .filter(p => this.pos === 'all' || p.pos === this.pos)
                .map(p => ({ ...p, s: this.totals[p.id] }))
                .filter(p => p.s && p.s.experience > 0)
                .sort((a, b) => b.s.experience - a.s.experience)
                .slice(0, 3);
        },
        detail(id) {
            return this.data.rows.filter(r => r[0] === id && (this.season === 'all' || r[1] === this.season) && (this.set === 'all' || r[2] === this.set))
                .map(r => ({ season: (this.data.seasons.find(s => s.id === r[1]) || {}).label, comp: (this.data.comps[r[1]] || {})[r[2]] || this.data.all[r[2]] || { key: 'league_1', label: r[2] }, s: this.add(this.empty(), r), order: this.data.seasons.findIndex(s => s.id === r[1]) }))
                .sort((a, b) => a.order - b.order);
        },
        sheets(p) { return ['goalkeeper', 'defender'].includes(p.pos) },
        sortBy(key) { if (this.sort === key) { this.dir = -this.dir } else { this.sort = key; this.dir = ['name', 'number'].includes(key) ? 1 : -1 } },
        num(v) { return Number.isInteger(v) ? String(v) : v.toFixed(1).replace('.', ',') },
        exp(v) { return (+v).toFixed(1).replace('.', ',') },
        bar(g) { return g ? Math.max(3, Math.round(Math.min(g[0], 6) / 6 * 18)) : 2 },
        dots(g) { return g ? [...Array(g[1]).fill('bg-amber-400'), ...Array(g[2]).fill('bg-sky-400')].slice(0, 3) : [] },
        tip(g, i) {
            const m = (this.data.formMatches[i] || {}).opponent || '';
            return g ? m + ': ' + this.exp(g[0]) + ' ' + @js(__('exp.')) + (g[1] ? ', G ' + g[1] : '') + (g[2] ? ', A ' + g[2] : '') : m + ': ' + @js(__('not in the squad'));
        },
        scroll(dir) { this.$refs.seasons.scrollBy({ left: dir * 220, behavior: 'smooth' }) },
    }">
    {{-- Sezony: „Wszystkie” na stałe, reszta przewijana od bieżącego wstecz --}}
    <div class="lech-banner relative overflow-hidden rounded-2xl px-4 py-4 sm:px-5">
        <div class="relative flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0">
                <h2 class="font-display text-xl font-bold text-white">{{ __('Team squad') }}</h2>
                <p class="text-sm text-lech-100">{{ $teamName }} · {{ __('players fielded by this team') }}</p>
            </div>
            <div class="flex min-w-0 max-w-full items-center gap-1 rounded-full bg-white/10 p-1">
                <button type="button" x-on:click="pickSeason('all')" x-bind:class="season === 'all' ? 'bg-white text-lech-800 shadow' : 'text-white/80 hover:text-white'"
                    class="shrink-0 whitespace-nowrap rounded-full px-3 py-1.5 text-xs font-bold transition">{{ __('All seasons') }}</button>
                <button type="button" x-on:click="scroll(-1)" class="hidden shrink-0 rounded-full p-1 text-white/70 hover:bg-white/10 hover:text-white sm:block" aria-label="{{ __('Previous') }}">
                    <x-ui.icon name="chevron-left" variant="micro" />
                </button>
                <div x-ref="seasons" class="flex min-w-0 snap-x gap-1 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                    <template x-for="s in data.seasons" :key="s.id">
                        <button type="button" x-on:click="pickSeason(s.id)" x-bind:class="season === s.id ? 'bg-white text-lech-800 shadow' : 'text-white/80 hover:text-white'"
                            class="shrink-0 snap-start whitespace-nowrap rounded-full px-3 py-1.5 text-xs font-bold transition" x-text="s.label"></button>
                    </template>
                </div>
                <button type="button" x-on:click="scroll(1)" class="hidden shrink-0 rounded-full p-1 text-white/70 hover:bg-white/10 hover:text-white sm:block" aria-label="{{ __('Next') }}">
                    <x-ui.icon name="chevron-right" variant="micro" />
                </button>
            </div>
        </div>
    </div>

    {{-- Sumy dla wybranego sezonu i rozgrywek: kafle z ikoną w kolorze, doświadczenie jako wyróżniony kafel w barwach klubu --}}
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="relative overflow-hidden rounded-2xl border border-ui-line bg-ui-surface p-4">
            <span class="pointer-events-none absolute -end-6 -top-6 size-24 rounded-full bg-sky-400/10"></span>
            <div class="relative flex items-center gap-2">
                <span class="grid size-8 place-items-center rounded-lg bg-sky-400/15 text-sky-600 dark:text-sky-300"><x-ui.icon name="user-group" variant="mini" class="size-4" /></span>
                <p class="text-[11px] font-bold uppercase tracking-wider text-ui-muted">{{ __('Fielded') }}</p>
            </div>
            <p class="relative mt-3 font-display text-3xl font-bold leading-none tabular-nums" x-text="tiles.fielded"></p>
            <div class="relative mt-1"><p class="truncate text-xs text-ui-muted" x-text="@js(__('competitions: '))+ tiles.comps"></p></div>
        </div>
        <div class="relative overflow-hidden rounded-2xl border border-ui-line bg-ui-surface p-4">
            <span class="pointer-events-none absolute -end-6 -top-6 size-24 rounded-full bg-amber-400/10"></span>
            <div class="relative flex items-center gap-2">
                <span class="grid size-8 place-items-center rounded-lg bg-amber-400/15 text-amber-600 dark:text-amber-300"><x-ui.icon name="bolt" variant="mini" class="size-4" /></span>
                <p class="text-[11px] font-bold uppercase tracking-wider text-ui-muted">{{ __('Goals + assists') }}</p>
            </div>
            <p class="relative mt-3 font-display text-3xl font-bold leading-none tabular-nums" x-text="tiles.goals + tiles.assists"></p>
            <div class="relative mt-1"><p class="truncate text-xs text-ui-muted"> <span x-text="tiles.goals"></span> G · <span x-text="tiles.assists"></span> A</p></div>
        </div>
        <div class="relative overflow-hidden rounded-2xl border border-ui-line bg-ui-surface p-4">
            <span class="pointer-events-none absolute -end-6 -top-6 size-24 rounded-full bg-emerald-400/10"></span>
            <div class="relative flex items-center gap-2">
                <span class="grid size-8 place-items-center rounded-lg bg-emerald-400/15 text-emerald-600 dark:text-emerald-300"><x-ui.icon name="shield-check" variant="mini" class="size-4" /></span>
                <p class="text-[11px] font-bold uppercase tracking-wider text-ui-muted">{{ __('Clean sheets') }}</p>
            </div>
            <p class="relative mt-3 font-display text-3xl font-bold leading-none tabular-nums" x-text="tiles.clean_sheets"></p>
            <div class="relative mt-1"><p class="truncate text-xs text-ui-muted">{{ __('defence points') }}: <span x-text="tiles.defense"></span></p></div>
        </div>
        <div class="lech-banner relative overflow-hidden rounded-2xl p-4 text-white">
            <span class="ui-stripes pointer-events-none absolute inset-0 opacity-60"></span>
            <div class="relative flex items-center gap-2">
                <span class="grid size-8 place-items-center rounded-lg bg-white/15 text-(--club-accent)"><x-ui.icon name="sparkles" variant="mini" class="size-4" /></span>
                <p class="text-[11px] font-bold uppercase tracking-wider text-lech-100">{{ __('Experience earned') }}</p>
            </div>
            <p class="relative mt-3 font-display text-3xl font-bold leading-none tabular-nums text-(--club-accent)" x-text="exp(tiles.experience)"></p>
            <p class="relative mt-1 truncate text-xs text-lech-100" x-text="tiles.best ? @js(__('most: ')) + tiles.best : '–'"></p>
        </div>
    </div>

    {{-- Podium: trzej zawodnicy z największym doświadczeniem w wybranym sezonie, rozgrywkach i pozycji --}}
    <div class="grid gap-3 sm:grid-cols-3" x-show="top.length" x-cloak>
        <template x-for="(p, i) in top" :key="p.id">
            <button type="button" x-on:click="open = p.id; $nextTick(() => document.getElementById('sq-row-' + p.id)?.scrollIntoView({ behavior: 'smooth', block: 'center' }))"
                class="lech-banner group relative overflow-hidden rounded-2xl p-4 text-left text-white transition hover:-translate-y-0.5">
                <span class="ui-stripes pointer-events-none absolute inset-0 opacity-60"></span>
                <span class="relative flex items-start justify-between gap-3">
                    <span class="flex min-w-0 items-center gap-3">
                        <span x-bind:class="tone[p.pos]" class="grid size-11 shrink-0 place-items-center rounded-xl text-base font-black tabular-nums shadow-lg ring-2 ring-white/20" x-text="p.number ?? '–'"></span>
                        <span class="min-w-0">
                            <span class="mb-1 inline-block rounded-full bg-white/12 px-2 py-0.5 text-[11px] font-bold uppercase tracking-wider text-lech-100 ring-1 ring-white/15" x-text="p.posLabel"></span>
                            <span class="block truncate font-display text-lg font-bold leading-tight" x-text="p.name"></span>
                        </span>
                    </span>
                    <span class="grid size-8 shrink-0 place-items-center rounded-full text-sm font-black"
                        x-bind:class="['bg-amber-400 text-amber-950', 'bg-zinc-200 text-zinc-800', 'bg-orange-300 text-orange-950'][i]" x-text="i + 1"></span>
                </span>
                <span class="relative mt-4 flex items-end justify-between gap-3">
                    <span class="flex flex-wrap gap-1.5 text-xs font-semibold">
                        <span class="rounded-full bg-white/10 px-2 py-0.5 ring-1 ring-white/15"><span x-text="p.s.fielded"></span> {{ __('Fielded') }}</span>
                        <span x-show="p.s.goals" class="rounded-full bg-amber-400/20 px-2 py-0.5 text-amber-200 ring-1 ring-amber-300/30">G <span x-text="p.s.goals"></span></span>
                        <span x-show="p.s.assists" class="rounded-full bg-sky-400/20 px-2 py-0.5 text-sky-200 ring-1 ring-sky-300/30">A <span x-text="p.s.assists"></span></span>
                    </span>
                    <span class="text-right">
                        <span class="block font-display text-3xl font-bold leading-none tabular-nums text-(--club-accent)" x-text="exp(p.s.experience)"></span>
                        <span class="text-[11px] font-semibold uppercase tracking-wider text-lech-200">{{ __('Exp.') }}</span>
                    </span>
                </span>
            </button>
        </template>
    </div>

    <div class="overflow-hidden rounded-2xl border border-ui-line bg-ui-surface shadow-sm">
        {{-- Rozgrywki (w barwach systemu) i pozycje --}}
        {{-- Telefon (18.11.2026): rozgrywki w siatce po dwa, przyciski tej samej wysokości i szerokości, pozycje na całą szerokość --}}
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-ui-line px-4 py-3">
            <div class="grid w-full grid-cols-2 gap-1.5 sm:flex sm:w-auto sm:flex-wrap">
                <button type="button" x-on:click="set = 'all'; open = null" x-bind:class="set === 'all' ? 'bg-club text-club-ink border-club' : 'border-ui-line text-ui-muted hover:text-ui-ink'"
                    class="col-span-2 h-8 truncate rounded-full border px-3 text-xs font-bold transition">{{ __('All competitions') }}</button>
                <template x-for="[key, comp] in Object.entries(comps)" :key="key">
                    <button type="button" x-on:click="set = key; open = null" x-bind:style="styles[comp.key] || styles['league_1']"
                        x-bind:class="set === key ? 'ring-2 ring-amber-400 ring-offset-2 ring-offset-ui-surface' : 'opacity-80 hover:opacity-100'"
                        class="comp-chip h-8 truncate rounded-full px-3 text-xs font-bold transition" x-text="comp.label"></button>
                </template>
            </div>
            <div class="grid w-full grid-cols-2 gap-1.5 sm:flex sm:w-auto sm:flex-wrap">
                @foreach ($positions as $posKey => $posLabel)
                    <button type="button" x-on:click="pos = '{{ $posKey }}'" title="{{ $posKey === 'all' ? $posLabel : \App\Enums\PlayerPosition::from($posKey)->label() }}"
                        x-bind:class="pos === '{{ $posKey }}' ? 'border-club bg-club text-club-ink shadow-sm' : 'border-ui-line bg-ui-surface text-ui-muted hover:border-club/40 hover:text-ui-ink'"
                        class="{{ $posKey === 'all' ? 'col-span-2' : '' }} h-8 whitespace-nowrap rounded-full border px-3.5 text-xs font-semibold transition">{{ $posLabel }}</button>
                @endforeach
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="border-b border-ui-line bg-ui-raised/60 text-[11px] font-bold uppercase tracking-wider text-ui-muted">
                    <tr>
                        @foreach (['number' => ['#', __('Number'), 'text-center'], 'name' => [__('Footballer'), __('Footballer'), 'text-left'], 'form' => [__('Form'), __('Form: experience from the last :count Lech matches', ['count' => \App\Support\MatchReport::FORM_MATCHES]), 'w-px text-left']] + collect($cols)->map(fn ($c) => [$c[0], $c[1], 'w-px text-right'])->all() + ['experience' => [__('Exp.'), __('Experience earned in this team'), 'w-px text-left pe-4']] as $key => [$short, $long, $align])
                            {{-- Numer, znaczek wychowanka i nazwisko stoją w miejscu przy przewijaniu w bok (24.12.2026) --}}
                            @php $pinned = in_array($key, ['number', 'name'], true); @endphp
                            <th @class([
                                $align, 'whitespace-nowrap py-2.5',
                                'pin-cell award-head sticky start-0 z-10 w-13 min-w-13 max-w-13 ps-3 pe-1' => $key === 'number',
                                'pin-cell award-head award-sticky sticky start-19 z-10 px-2.5 max-md:w-36 max-md:min-w-36 max-md:max-w-36' => $key === 'name',
                                'px-2.5' => ! $pinned,
                            ]) title="{{ $long }}" x-bind:class="sort === '{{ $key }}' && '{{ $pinned ? 'pin-sorted' : 'bg-club/[0.07]' }}'">
                                <button type="button" x-on:click="sortBy('{{ $key }}')" class="inline-flex items-center gap-1 uppercase hover:text-club" x-bind:class="sort === '{{ $key }}' && 'text-club'">
                                    {{ $short }}<span x-show="sort === '{{ $key }}'" x-text="dir > 0 ? '▲' : '▼'" class="text-[11px]"></span>
                                </button>
                            </th>
                            @if ($key === 'number')
                                {{-- Wychowankowie w osobnej, wąskiej kolumnie (16.12.2026) --}}
                                <th class="pin-cell award-head sticky start-13 z-10 w-6 min-w-6 max-w-6 px-0 py-2.5 text-center" title="{{ __('Academy') }}"><x-ui.icon name="academic-cap" variant="micro" class="mx-auto" /></th>
                            @endif
                        @endforeach
                    </tr>
                </thead>
                <template x-for="(p, row) in list" :key="p.id">
                    <tbody class="border-t border-ui-line/70 first:border-t-0">
                        <tr x-on:click="open = open === p.id ? null : p.id" x-bind:id="'sq-row-' + p.id"
                            x-bind:class="[p.idle ? 'text-ui-muted opacity-60' : 'text-ui-ink', open === p.id ? 'bg-club/[0.08] shadow-[inset_4px_0_0_var(--club-primary)]' : '']"
                            class="cursor-pointer transition-colors hover:bg-ui-raised/60">
                            {{-- Rozwinięty wiersz: barwa i pasek na przyklejonych komórkach (pełne tło zakryłoby barwę wiersza) --}}
                            <td x-bind:class="[sort === 'number' && 'pin-sorted', open === p.id && 'pin-hl shadow-[inset_4px_0_0_var(--club-primary)]']" class="pin-cell sticky start-0 z-10 w-13 min-w-13 max-w-13 py-2.5 pe-1 ps-3 text-center">
                                <span x-bind:class="tone[p.pos]" x-bind:title="p.posLabel"
                                    class="mx-auto grid size-9 place-items-center rounded-xl text-sm font-black tabular-nums shadow-sm ring-1 ring-black/10" x-text="p.number ?? '–'"></span>
                            </td>
                            <td x-bind:class="open === p.id && 'pin-hl'" class="pin-cell sticky start-13 z-10 w-6 min-w-6 max-w-6 px-0 py-2.5 text-center">
                                <template x-if="p.academy"><x-ui.icon name="academic-cap" variant="mini" class="mx-auto text-lech-600 dark:text-lech-300" title="{{ __('Academy') }}" /></template>
                            </td>
                            <td x-bind:class="[sort === 'name' && 'pin-sorted', open === p.id && 'pin-hl']" class="pin-cell award-sticky sticky start-19 z-10 px-2.5 py-2.5 max-md:w-36 max-md:min-w-36 max-md:max-w-36">
                                {{-- Pozycja zwykłym tekstem pod nazwiskiem (16.12.2026); na telefonie dłuższe nazwisko w dwóch wierszach --}}
                                <span class="block whitespace-nowrap text-[15px] font-semibold max-md:whitespace-normal" x-text="p.name"></span>
                                <span class="block text-xs text-ui-muted"><span x-text="p.posLabel"></span><template x-if="p.status"><span class="font-semibold" x-text="' · ' + p.status"></span></template></span>
                            </td>
                            <td x-bind:class="sort === 'form' && 'bg-club/[0.07]'" class="px-2.5 py-2.5">
                                <span class="inline-flex items-center gap-2">
                                    <span class="min-w-7 text-right font-semibold tabular-nums" x-bind:class="! p.form && 'text-zinc-300 dark:text-zinc-600'" x-text="exp(p.form)"></span>
                                    <span class="flex h-10 items-end gap-[2px]" aria-hidden="true">
                                        <template x-for="(g, i) in p.series" :key="i">
                                            <span class="flex w-1.5 flex-col items-center justify-end gap-px" x-bind:title="tip(g, i)">
                                                <template x-for="(dot, j) in dots(g)" :key="j">
                                                    <span class="size-1.5 rounded-full" x-bind:class="dot"></span>
                                                </template>
                                                <span class="w-full rounded-sm" x-bind:class="g ? 'bg-club' : 'bg-zinc-200 dark:bg-zinc-700'" x-bind:style="'height:' + bar(g) + 'px'"></span>
                                            </span>
                                        </template>
                                    </span>
                                </span>
                            </td>
                            @foreach (array_keys($cols) as $key)
                                <td x-bind:class="sort === '{{ $key }}' && 'bg-club/[0.07]'" class="px-2.5 py-2.5 text-right tabular-nums">
                                    @if ($key === 'cards')
                                        <span class="inline-flex items-center gap-1 text-xs">
                                            <span x-show="p.s.yellow" class="inline-flex items-center gap-0.5"><span class="h-3 w-2 rounded-[2px] bg-yellow-400"></span><span x-text="p.s.yellow"></span></span>
                                            <span x-show="p.s.red" class="inline-flex items-center gap-0.5"><span class="h-3 w-2 rounded-[2px] bg-red-600"></span><span x-text="p.s.red"></span></span>
                                        </span>
                                    @elseif (in_array($key, ['clean_sheets', 'defense'], true))
                                        <span x-show="! sheets(p)" class="text-zinc-300 dark:text-zinc-600">·</span>
                                        <span x-show="sheets(p)" x-bind:class="! p.s.{{ $key }} && 'text-zinc-300 dark:text-zinc-600'" x-text="p.s.{{ $key }}"></span>
                                    @elseif (in_array($key, ['goals', 'assists'], true))
                                        <span x-show="! p.s.{{ $key }}" class="text-zinc-300 dark:text-zinc-600">0</span>
                                        <span x-show="p.s.{{ $key }}" class="{{ $key === 'goals' ? 'bg-amber-400/20 text-amber-700 dark:text-amber-300' : 'bg-sky-400/20 text-sky-700 dark:text-sky-300' }} inline-grid min-w-6 place-items-center rounded-md px-1.5 py-0.5 text-xs font-bold" x-text="p.s.{{ $key }}"></span>
                                    @else
                                        <span x-bind:class="! p.s.{{ $key }} && 'text-zinc-300 dark:text-zinc-600'" x-text="p.s.{{ $key }}"></span>
                                    @endif
                                </td>
                            @endforeach
                            <td x-bind:class="sort === 'experience' && 'bg-club/[0.07]'" class="py-2.5 pe-4 ps-2.5">
                                <span class="flex items-center gap-2">
                                    <span class="w-11 font-display text-lg font-bold tabular-nums text-club" x-text="exp(p.s.experience)"></span>
                                    <span class="h-2 w-20 overflow-hidden rounded-full bg-ui-raised ring-1 ring-ui-line/60">
                                        <span class="block h-full rounded-full bg-club" x-bind:style="'width:' + Math.round(100 * p.s.experience / Math.max(1, ...list.map(x => x.s.experience))) + '%'"></span>
                                    </span>
                                </span>
                            </td>
                        </tr>
                        {{-- Rozwinięcie: dorobek w sezonach i rozgrywkach (w ramach filtrów) --}}
                        <tr x-show="open === p.id" x-cloak>
                            <td colspan="12" class="bg-ui-raised/50 px-4 py-3">
                                <template x-if="detail(p.id).length === 0">
                                    <p class="text-sm text-ui-muted">{{ __('Not fielded by this team in the selected season and competition.') }}</p>
                                </template>
                                <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                    <template x-for="(d, i) in detail(p.id)" :key="i">
                                        <div class="comp-banner rounded-xl px-3 py-2.5" x-bind:style="styles[d.comp.key] || styles['league_1']">
                                            <p class="relative z-10 flex items-center justify-between gap-2 text-xs font-bold uppercase tracking-wide">
                                                <span class="truncate" x-text="d.comp.label"></span><span class="shrink-0 opacity-80" x-text="d.season"></span>
                                            </p>
                                            <p class="relative z-10 mt-1.5 flex flex-wrap gap-x-3 gap-y-1 text-sm tabular-nums">
                                                <span><span x-text="d.s.fielded"></span> {{ __('Fielded') }}</span>
                                                <span x-show="d.s.goals">⚽ <span x-text="d.s.goals"></span></span>
                                                <span x-show="d.s.assists">A <span x-text="d.s.assists"></span></span>
                                                <span x-show="d.s.clean_sheets">{{ __('CS') }} <span x-text="d.s.clean_sheets"></span></span>
                                                <span class="ms-auto font-bold" x-text="'+' + exp(d.s.experience)"></span>
                                            </p>
                                        </div>
                                    </template>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </template>
            </table>
        </div>

        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-ui-line px-4 py-2.5 text-xs text-ui-muted">
            <span>{{ __('Click a column to sort, click a player to see his seasons and competitions in this team.') }}</span>
            <span class="inline-flex items-center gap-1.5"><span class="text-zinc-300">·</span>{{ __('Clean sheets and defence points count only for goalkeepers and defenders') }}</span>
            <span>{{ __('Grey: not fielded in the selected season and competition.') }}</span>
        </div>
    </div>
</div>
