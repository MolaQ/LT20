{{--
    Grafika kolejki w panelu (Promocja → Grafiki kolejki): obrazek w klubowym stylu do mediów społecznościowych.
    Zdjęcie robi przycisk x-share-image z data-share-size (1080 px szerokości, bez stopki). Format pochodzi z Alpine `fmt`
    na stronie: square (1:1), story (9:16), a od 09.12.2026 także post (4:5) i wide (1.91:1, link i Facebook). „Tekst” kopiuje gotowy opis posta.
    data-share-when (24.12.2026): pora publikacji („Przed meczem”) jako etykieta i słowo do szukania w galerii panelu.
    Użycie: <x-graphic-card :title="…" :when="…" :text="…" :badge="…"> treść grafiki </x-graphic-card>
--}}
@props(['title', 'when', 'text' => '', 'badge' => '', 'background' => null])

<div class="flex flex-col gap-2 rounded-xl border border-ui-line bg-ui-surface p-3">
    <div class="flex items-center justify-between gap-2 text-sm font-semibold">
        <span>{{ $title }}</span>
        <span class="text-xs font-normal text-ui-muted">{{ $when }}</span>
    </div>

    {{--
        08.12.2026: grafika ma zawsze 360 px szerokości (story 360 × 640), a na ekranie jest tylko skalowana do szerokości
        karty (graphicScale). Dzięki temu układ i wielkość napisów są takie same na każdym ekranie i na obrazku 1080 px,
        a treść nie wychodzi poza kadr w wąskiej kolumnie. :style jako obiekt, bo napis zastąpiłby styl z tłem grafiki
        (09.12.2026: w jasnym motywie grafiki były białe na białym).
    --}}
    <div x-data="graphicScale" class="relative w-full overflow-hidden rounded-lg" :style="{ height: `${height}px` }">
        <div data-share-target data-share-size="1080" data-share-text="{{ $text }}" data-share-when="{{ $when }}" data-fit-more="{{ __('and :n more') }}"
            class="relative w-[360px] origin-top-left overflow-hidden rounded-lg text-white"
            :class="{ story: 'aspect-[9/16]', post: 'aspect-[4/5]', wide: 'aspect-[1200/630]' }[fmt] ?? 'aspect-square'"
            :style="{ transform: `scale(${scale})` }"
            style="background: {{ $background ?? 'linear-gradient(135deg, #061331 0%, #0b1f4d 45%, #1740b0 100%)' }}">
            {{ $slot }}
            <div class="absolute right-2 bottom-2" data-share-hide>
                <x-share-image :title="$title" class="bg-black/40 text-white" />
            </div>
        </div>
    </div>

    @if (filled($text))
        <button type="button" class="rounded-md border border-ui-line px-2 py-1.5 text-xs hover:bg-ui-raised"
            x-data="{ done: false }"
            @click="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from($text) }}).then(() => { done = true; setTimeout(() => done = false, 2000) })">
            <span x-show="!done">{{ __('Copy the post text') }}</span>
            <span x-show="done" x-cloak>{{ __('Copied') }}</span>
        </button>
    @endif
    @if (filled($badge))
        <div class="text-xs text-ui-muted">{{ $badge }}</div>
    @endif
</div>
