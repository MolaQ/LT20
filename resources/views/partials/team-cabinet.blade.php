{{--
    Gablota z trofeami drużyny (wydzielona 16.12.2026): w zakładkach „Przegląd” i „Nagrody” profilu. Parametry: $cabinet, $icons, opcjonalnie $standIn (false: właściciel ukrył trofeum zastępcze) i $teamUser (oznaczenie na X).
    Same trofea na półprzezroczystych kafelkach (x-trophy-cabinet). Drużyna bez trofeów dostaje trofeum zastępcze z panelu
    (CabinetPlaceholder, np. puszka „Zero tituli”, w pełnych kolorach); znika przy pierwszym prawdziwym trofeum.
--}}
@php
    $cabStandIn = count($cabinet) === 0 && ($standIn ?? true) ? \App\Models\CabinetPlaceholder::active() : null;
    if ($cabStandIn) {
        $cabinet = [$cabStandIn->item()];
        $icons = [\App\Models\CabinetPlaceholder::KEY => $cabStandIn->url()] + $icons;
    }
@endphp
<x-ui.card data-share-target class="space-y-4">
    <div class="flex items-center justify-between gap-2">
        <x-ui.heading size="lg">{{ __('Trophy cabinet') }}</x-ui.heading>
        <x-share-image :title="__('Trophy cabinet')" class="text-ui-muted" />
        {{-- Oznaczenie właściciela gabloty w poście na X (2.4.132) --}}
        <x-x-mention :team="$teamUser ?? null" />
    </div>

    @if (count($cabinet) === 0)
        <x-ui.text>{{ __('No trophies yet.') }}</x-ui.text>
    @elseif ($cabStandIn)
        {{-- Samo trofeum zastępcze stoi pośrodku --}}
        <x-trophy-cabinet :items="$cabinet" :icons="$icons" :scales="[\App\Models\CabinetPlaceholder::KEY => $cabStandIn->scale ?? 100]" class="!grid-cols-1 justify-items-center [&>div]:w-full [&>div]:max-w-56" />
    @else
        {{-- Trzy części (2.4.179): Trofea, Nagrody i wyróżnienia, Pamiątki --}}
        <x-trophy-cabinet-sections :items="$cabinet" :icons="$icons" />
    @endif
</x-ui.card>
