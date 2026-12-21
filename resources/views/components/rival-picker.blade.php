{{--
    Pole „Rywal” z podpowiedziami (20.12.2026), zamiast <datalist> (partials.rival-names), który na telefonach działał różnie.
    Lista: rywale z bazy (panel Rywale, z paskiem barw i skrótem) i dawni rywale z kalendarza Lecha, których nie ma w bazie.
    Podpowiedzi pokazują się pod polem (nie jako pływające okienko), więc w arkuszu na telefonie nic ich nie przycina.
    model = właściwość Livewire (domyślnie opponent), live = po wyborze albo wyjściu z pola od razu odśwież komponent.
--}}
@props(['model' => 'opponent', 'label' => null, 'live' => false, 'placeholder' => 'Legia Warszawa'])

@php
    $rivals = collect();
    try {
        $rivals = \App\Models\Rival::orderBy('name')->get(['name', 'short_name', 'colors'])
            ->map(fn ($r) => ['name' => $r->name, 'short' => (string) $r->short_name, 'stripe' => \App\Models\Rival::stripe($r->colors ?? [])]);
        $known = $rivals->map(fn ($r) => mb_strtolower($r['name']))->flip();
        $past = \App\Models\LechMatch::where('opponent', '!=', '')->distinct()->orderBy('opponent')->pluck('opponent')
            ->reject(fn ($name) => $known->has(mb_strtolower($name)))
            ->map(fn ($name) => ['name' => $name, 'short' => '', 'stripe' => '']);
        $rivals = $rivals->concat($past)->values();
    } catch (\Illuminate\Database\QueryException) {
        // Tabela jeszcze bez migracji: pole bez podpowiedzi.
    }
    $id = 'rival-'.$model;
@endphp

<div {{ $attributes->class('flex flex-col gap-1') }} x-data="rivalPicker(@js($rivals), $wire.entangle(@js($model)), @js((bool) $live))" @keydown.escape="if (open && hits.length) { $event.stopPropagation(); open = false }">
    <label for="{{ $id }}" class="text-sm font-semibold">{{ $label ?? __('Opponent') }}</label>
    <span class="relative flex items-center">
        <x-ui.icon name="magnifying-glass" variant="mini" class="pointer-events-none absolute start-3 size-4 text-ui-muted" />
        <input id="{{ $id }}" x-ref="field" type="text" x-model="value" placeholder="{{ $placeholder }}"
            autocomplete="off" autocorrect="off" autocapitalize="words" spellcheck="false" enterkeyhint="done"
            role="combobox" aria-autocomplete="list" :aria-expanded="open && hits.length > 0" aria-controls="{{ $id }}-list"
            @input="typed()" @focus="open = true" @blur="blur()"
            @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)"
            @keydown.enter="if (open && hits.length) { $event.preventDefault(); pick(hits[active]) }"
            class="h-11 w-full rounded-xl border border-ui-line bg-ui-surface ps-9 pe-11 text-base text-ui-ink placeholder:text-ui-muted focus:border-club focus:outline-none focus:ring-2 focus:ring-club/30">
        <button type="button" x-show="value" x-cloak @click="clear()" class="absolute end-1.5 grid size-8 place-items-center rounded-lg text-ui-muted hover:text-ui-ink" aria-label="{{ __('Clear') }}">
            <x-ui.icon name="x-mark" variant="mini" class="size-4" />
        </button>
    </span>

    <ul id="{{ $id }}-list" role="listbox" x-show="open && hits.length" x-cloak data-sheet-nodrag
        class="max-h-64 overflow-y-auto overscroll-contain rounded-xl border border-ui-line bg-ui-surface p-1 shadow-sm">
        <template x-for="(rival, i) in hits" :key="rival.name">
            <li role="option" :aria-selected="i === active">
                <button type="button" tabindex="-1" @mousedown.prevent @click="pick(rival)" @mouseenter="active = i"
                    :class="i === active ? 'bg-ui-raised' : ''" class="flex min-h-11 w-full items-center gap-3 rounded-lg px-2.5 py-2 text-start text-sm">
                    <span class="h-3 w-8 shrink-0 rounded-full ring-1 ring-ui-line" :style="rival.stripe" :class="rival.stripe ? '' : 'opacity-40'"></span>
                    <span class="min-w-0 flex-1 truncate font-medium" x-text="rival.name"></span>
                    <span class="shrink-0 text-xs text-ui-muted" x-show="rival.short" x-text="rival.short"></span>
                </button>
            </li>
        </template>
    </ul>

    @error($model)<span class="text-xs text-bad">{{ $message }}</span>@enderror
</div>
