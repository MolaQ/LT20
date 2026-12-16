{{--
    Gablota trofeów (profil zespołu, profil bota, podgląd w panelu Hall of Fame). Puchary stoją na półce (wyrównane do dołu),
    a ich wysokość idzie za hierarchią (HallOfFame::trophyScale): Liga Legend, mistrz Ekstraklasy i Liga Mistrzów największe,
    nagrody indywidualne najmniejsze. Wielkości (procent) ustawia się w panelu Hall of Fame.
    $items: lista {key, label, count, seasons}; $icons: klucz => adres ikony;
    $scales: opcjonalnie klucz => procent (podgląd w panelu przed zapisem).
    glass (16.12.2026): półki jak matowe szkło na zdjęciu gabloty (CabinetBackdrop), napisy białe.
--}}
@props(['items' => [], 'icons' => [], 'scales' => [], 'glass' => false])

<div {{ $attributes->class('grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4') }}>
    @foreach ($items as $item)
        @php
            $scale = isset($scales[$item['key']]) && is_numeric($scales[$item['key']])
                ? max(\App\Support\HallOfFame::SCALE_MIN, min(\App\Support\HallOfFame::SCALE_MAX, (int) $scales[$item['key']]))
                : \App\Support\HallOfFame::trophyScale($item['key']);
            $height = (int) round(96 * $scale / 100);
        @endphp
        <div @class(['flex flex-col items-center gap-2 rounded-xl border p-4 text-center', 'border-ui-line' => ! $glass, 'border-white/20 bg-white/10 text-white backdrop-blur-sm' => $glass]) wire:key="cab-{{ $item['key'] }}">
            {{-- Półka: stała wysokość, puchar przy dolnej krawędzi --}}
            <div class="flex h-24 w-full items-end justify-center border-b-2 border-amber-700/30 pb-0.5 dark:border-amber-300/20">
                <div class="relative" style="height: {{ $height }}px">
                    @if (isset($icons[$item['key']]))
                        <img loading="lazy" decoding="async" src="{{ $icons[$item['key']] }}" alt="{{ __('Trophy') }}" title="{{ __('Trophy') }}" class="h-full w-auto object-contain drop-shadow-md">
                    @else
                        <x-ui.icon name="trophy" class="h-full w-auto text-amber-500" />
                    @endif
                    @if (($item['count'] ?? 1) > 1)
                        <span class="absolute -right-3 -top-1 rounded-full bg-amber-500 px-1.5 text-xs font-bold text-white">×{{ $item['count'] }}</span>
                    @endif
                </div>
            </div>
            <span class="text-sm font-medium">{{ $item['label'] }}</span>
            @if (!empty($item['seasons']))
                <span @class(['text-xs', 'text-ui-muted' => ! $glass, 'text-white/75' => $glass])>{{ implode(', ', $item['seasons']) }}</span>
            @endif
        </div>
    @endforeach
</div>
