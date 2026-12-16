{{--
    Gablota z trofeami drużyny (wydzielona 16.12.2026): w zakładkach „Przegląd” i „Nagrody” profilu. Parametry: $cabinet, $icons.
    Od 16.12.2026 z grafiką w tle z panelu (Hall of Fame → Grafiki gabloty): osobna dla pustej gabloty i dla gabloty z trofeami.
    Bez wybranej grafiki zwykła karta jak dotąd.
--}}
@php($cabEmpty = count($cabinet) === 0)
@php($cabBackdrop = \App\Models\CabinetBackdrop::for($cabEmpty))
@if ($cabBackdrop)
    <x-cabinet-backdrop :backdrop="$cabBackdrop" data-share-target class="flex flex-col">
        <div class="flex items-center justify-between gap-2 p-4 sm:p-5">
            <x-ui.heading size="lg" class="!text-white drop-shadow">{{ __('Trophy cabinet') }}</x-ui.heading>
            <x-share-image :title="__('Trophy cabinet')" class="text-white" />
        </div>
        @if ($cabEmpty)
            <p class="mt-auto p-4 text-sm font-semibold text-white/90 drop-shadow sm:p-5">{{ __('No trophies yet.') }}</p>
        @else
            <x-trophy-cabinet :items="$cabinet" :icons="$icons" glass class="mt-auto p-4 pt-0 sm:p-5 sm:pt-0" />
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
            <x-trophy-cabinet :items="$cabinet" :icons="$icons" />
        @endif
    </x-ui.card>
@endif
