{{--
    Zakładki działu „Grafiki” w panelu (24.12.2026, App\Support\AdminGraphics): wszystkie strony z grafikami w jednym miejscu.
    Na telefonie pasek przewija się w bok, bieżąca zakładka przewija się do widoku.
    Użycie: <x-admin-graphics-tabs /> nad nagłówkiem strony.
--}}
@php $tabs = \App\Support\AdminGraphics::tabs(); @endphp

@if (count($tabs) > 1)
    <nav aria-label="{{ __('Graphics') }}" class="-mx-1 overflow-x-auto px-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
        x-data x-init="$el.querySelector('[aria-current=page]')?.scrollIntoView({ inline: 'center', block: 'nearest' })">
        <div class="flex w-max gap-1 rounded-2xl border border-ui-line bg-ui-surface p-1">
            @foreach ($tabs as $tab)
                @php $active = request()->routeIs($tab['route']); @endphp
                <a href="{{ route($tab['route']) }}" wire:navigate @if ($active) aria-current="page" @endif
                    @class([
                        'inline-flex items-center gap-1.5 whitespace-nowrap rounded-xl px-3 py-2 text-sm font-semibold transition',
                        'bg-club text-club-ink shadow-sm' => $active,
                        'text-ui-muted hover:bg-ui-raised hover:text-ui-ink' => ! $active,
                    ])>
                    <x-ui.icon :name="$tab['icon']" variant="mini" class="size-4" />
                    {{ $tab['label'] }}
                </a>
            @endforeach
        </div>
    </nav>
@endif
