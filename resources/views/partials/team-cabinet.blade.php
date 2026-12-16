{{--
    Gablota z trofeami drużyny (wydzielona 16.12.2026): w zakładkach „Przegląd” i „Nagrody” profilu. Parametry: $cabinet, $icons.
    Od 16.12.2026 z grafiką w tle z panelu (Hall of Fame → Grafiki gabloty): osobna dla pustej gabloty i dla gabloty z trofeami.
    Bez wybranej grafiki zwykła karta jak dotąd. Pusta gablota z trofeum zastępczym z panelu (CabinetPlaceholder, np. puszka
    „Zero tituli”) pokazuje je jak puchar; znika przy pierwszym prawdziwym trofeum.
--}}
@php
    $cabEmpty = count($cabinet) === 0;
    $cabBackdrop = \App\Models\CabinetBackdrop::for($cabEmpty);
    $cabStandIn = $cabEmpty ? \App\Models\CabinetPlaceholder::active() : null;
    if ($cabStandIn) {
        $cabinet = [$cabStandIn->item()];
        $icons = [\App\Models\CabinetPlaceholder::KEY => $cabStandIn->url()] + $icons;
        $cabEmpty = false;
    }
    $cabScales = $cabStandIn ? [\App\Models\CabinetPlaceholder::KEY => 100] : [];
    // Samo trofeum zastępcze stoi pośrodku gabloty.
    $cabSolo = $cabStandIn ? '!grid-cols-1 justify-items-center [&>div]:w-full [&>div]:max-w-56' : '';
@endphp
@if ($cabBackdrop)
    <x-cabinet-backdrop :backdrop="$cabBackdrop" data-share-target class="flex flex-col">
        <div class="flex items-center justify-between gap-2 p-4 sm:p-5">
            <x-ui.heading size="lg" class="!text-white drop-shadow">{{ __('Trophy cabinet') }}</x-ui.heading>
            <x-share-image :title="__('Trophy cabinet')" class="text-white" />
        </div>
        @if ($cabEmpty)
            <p class="mt-auto p-4 text-sm font-semibold text-white/90 drop-shadow sm:p-5">{{ __('No trophies yet.') }}</p>
        @else
            <x-trophy-cabinet :items="$cabinet" :icons="$icons" :scales="$cabScales" glass class="mt-auto p-4 pt-0 sm:p-5 sm:pt-0 {{ $cabSolo }}" />
        @endif
    </x-cabinet-backdrop>
@else
    <x-ui.card data-share-target class="space-y-4">
        <div class="flex items-center justify-between gap-2">
            <x-ui.heading size="lg">{{ __('Trophy cabinet') }}</x-ui.heading>
            <x-share-image :title="__('Trophy cabinet')" class="text-ui-muted" />
        </div>

        @if ($cabEmpty)
            <x-ui.text>{{ __('No trophies yet.') }}</x-ui.text>
        @else
            <x-trophy-cabinet :items="$cabinet" :icons="$icons" :scales="$cabScales" :class="$cabSolo" />
        @endif
    </x-ui.card>
@endif
