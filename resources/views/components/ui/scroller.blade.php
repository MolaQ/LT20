{{--
    Pasek przewijany w bok bez widocznego suwaka (09.12.2026): na telefonie przesuwanie palcem, na komputerze strzałki
    po bokach, widoczne tylko wtedy, gdy jest dokąd przewinąć (jak pasek meczów Lecha na stronie głównej).
    Atrybuty (class, x-init, wire:key) trafiają do przewijanego elementu. Użycie: <x-ui.scroller class="p-4">…</x-ui.scroller>
--}}
<div class="relative" x-data="{ left: false, right: false, check() { const n = this.$refs.strip; this.left = n.scrollLeft > 4; this.right = n.scrollLeft + n.clientWidth < n.scrollWidth - 4 }, go(dir) { const n = this.$refs.strip; n.scrollBy({ left: dir * n.clientWidth * 0.8, behavior: 'smooth' }) } }"
    x-init="$nextTick(() => check())" @resize.window.debounce.150ms="check()">
    <div x-ref="strip" @scroll.debounce.50ms="check()" data-no-swipe {{ $attributes->class('overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden') }}>
        {{ $slot }}
    </div>
    <button type="button" x-show="left" x-cloak x-transition.opacity @click="go(-1)" aria-label="{{ __('Scroll left') }}"
        class="absolute left-1.5 top-1/2 z-10 hidden size-8 -translate-y-1/2 place-items-center rounded-full bg-ui-surface text-club shadow-md ring-1 ring-ui-line hover:bg-ui-raised sm:grid">
        <x-ui.icon name="chevron-left" variant="micro" class="size-4" />
    </button>
    <button type="button" x-show="right" x-cloak x-transition.opacity @click="go(1)" aria-label="{{ __('Scroll right') }}"
        class="absolute right-1.5 top-1/2 z-10 hidden size-8 -translate-y-1/2 place-items-center rounded-full bg-ui-surface text-club shadow-md ring-1 ring-ui-line hover:bg-ui-raised sm:grid">
        <x-ui.icon name="chevron-right" variant="micro" class="size-4" />
    </button>
</div>
