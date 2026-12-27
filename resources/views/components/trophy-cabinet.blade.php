{{--
    Gablota trofeów (profil zespołu, profil bota, podgląd w panelu Hall of Fame i w panelu Gablota). Puchary stoją
    na półprzezroczystych kafelkach (wyrównane do dołu), a ich wysokość idzie za hierarchią (HallOfFame::trophyScale):
    Liga Legend, mistrz Ekstraklasy i Liga Mistrzów największe, nagrody indywidualne najmniejsze. Wielkości (procent)
    ustawia się w panelu Hall of Fame.
    $items: lista {key, label, count, seasons, note?, faded?, hint?, url?} (hint: krótkie wyjaśnienie pod nazwą, url: cały kafelek
    prowadzi do strony z zasadami, np. Niebieski proporzec od 27.12.2026); $icons: klucz => adres ikony;
    $scales: opcjonalnie klucz => procent (podgląd w panelu przed zapisem).
    Od 16.12.2026: sezony rzymskimi cyframi jako „SEZON I” albo „SEZONY: I, III”; note zamiast sezonów (np. „od zawsze”
    pod trofeum zastępczym), faded = dawniej przygaszony puchar; od 16.12.2026 trofeum zastępcze stoi w pełnych kolorach (30% krycia było słabo widoczne na telefonie).
--}}
@props(['items' => [], 'icons' => [], 'scales' => []])

<div {{ $attributes->class('grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4') }}>
    @foreach ($items as $item)
        @php
            $scale = isset($scales[$item['key']]) && is_numeric($scales[$item['key']])
                ? max(\App\Support\HallOfFame::SCALE_MIN, min(\App\Support\HallOfFame::SCALE_MAX, (int) $scales[$item['key']]))
                : \App\Support\HallOfFame::trophyScale($item['key']);
            $height = (int) round(96 * $scale / 100);
            $seasons = array_values($item['seasons'] ?? []);
        @endphp
        <div class="group relative flex h-full flex-col items-center gap-1.5 overflow-hidden rounded-2xl bg-ui-raised/45 p-4 text-center ring-1 ring-ui-line transition hover:bg-ui-raised/70"
            wire:key="cab-{{ $item['key'] }}">
            {{-- Delikatna poświata za pucharem --}}
            <span @class(['pointer-events-none absolute inset-x-0 top-0 h-28 bg-[radial-gradient(closest-side,rgb(245_158_11/0.16),transparent)]']) aria-hidden="true"></span>
            {{-- Półka: stała wysokość, puchar przy dolnej krawędzi, cień pod spodem --}}
            <div class="relative flex h-24 w-full items-end justify-center pb-1">
                <span class="absolute bottom-0 left-1/2 h-1.5 w-16 -translate-x-1/2 rounded-full bg-black/15 blur-[3px] dark:bg-black/40" aria-hidden="true"></span>
                <div @class(['relative transition group-hover:-translate-y-0.5']) style="height: {{ $height }}px">
                    @if (isset($icons[$item['key']], $item['display'], \App\Support\Pennant::DISPLAY[$item['key']]))
                        {{-- Trofea Niebieskiego proporca (27.12.2026): liczba kolejek albo dni na wyświetlaczu wbudowanym w podstawę --}}
                        @php [$dl, $dt, $dw, $dh] = \App\Support\Pennant::DISPLAY[$item['key']]; @endphp
                        <span class="relative block h-full">
                            <img loading="lazy" decoding="async" src="{{ $icons[$item['key']] }}" alt="{{ $item['label'] }}" title="{{ $item['label'] }}" class="h-full w-auto object-contain drop-shadow-md">
                            <span class="absolute flex items-center justify-center py-[1.5%]" style="left: {{ $dl }}%; top: {{ $dt }}%; width: {{ $dw }}%; height: {{ $dh }}%">{!! \App\Support\Pennant::sevenSegment((int) $item['display']) !!}</span>
                        </span>
                    @elseif (isset($icons[$item['key']]))
                        <img loading="lazy" decoding="async" src="{{ $icons[$item['key']] }}" alt="{{ $item['label'] }}" title="{{ $item['label'] }}" class="h-full w-auto object-contain drop-shadow-md">
                    @else
                        <x-ui.icon name="trophy" class="h-full w-auto text-amber-500" />
                    @endif
                </div>
                @if (($item['count'] ?? 1) > 1)
                    <span class="absolute right-1 top-0 rounded-full bg-amber-500 px-2 py-0.5 text-[11px] font-black tabular-nums text-white shadow-sm">×{{ $item['count'] }}</span>
                @endif
            </div>
            {{-- Nazwa w polu na dwie linie, sezony przy dolnej krawędzi: kafelki w rzędzie mają równe wysokości i wyrównane napisy --}}
            <span @class(['mt-1 flex min-h-[2.5rem] items-center text-sm font-semibold leading-tight', 'relative' => blank($item['url'] ?? null)])>
                @if (filled($item['url'] ?? null))
                    <a href="{{ $item['url'] }}" wire:navigate class="line-clamp-2 after:absolute after:inset-0 after:content-[''] hover:text-club">{{ $item['label'] }}</a>
                @else
                    <span class="line-clamp-2">{{ $item['label'] }}</span>
                @endif
            </span>
            @if (filled($item['hint'] ?? null))
                <span class="relative -mt-0.5 text-xs leading-snug text-ui-muted">{{ $item['hint'] }}</span>
            @endif
            @if (filled($item['note'] ?? null))
                <span class="relative mt-auto text-[11px] font-semibold uppercase tracking-wider text-ui-muted">{{ $item['note'] }}</span>
            @elseif ($seasons !== [])
                <span class="relative mt-auto text-[11px] font-semibold uppercase tracking-wider text-ui-muted">
                    {{ count($seasons) === 1 ? __('Season :list', ['list' => $seasons[0]]) : __('Seasons: :list', ['list' => implode(', ', $seasons)]) }}
                </span>
            @endif
        </div>
    @endforeach
</div>
