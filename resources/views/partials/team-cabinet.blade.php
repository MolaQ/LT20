{{-- Gablota z trofeami drużyny (wydzielona 16.12.2026): w zakładkach „Przegląd” i „Nagrody” profilu. Parametry: $cabinet, $icons. --}}
<x-ui.card data-share-target class="space-y-4">
    <div class="flex items-center justify-between gap-2">
        <x-ui.heading size="lg">{{ __('Trophy cabinet') }}</x-ui.heading>
        <x-share-image :title="__('Trophy cabinet')" class="text-ui-muted" />
    </div>

    @if (count($cabinet) === 0)
        <x-ui.text>{{ __('No trophies yet.') }}</x-ui.text>
    @else
        <x-trophy-cabinet :items="$cabinet" :icons="$icons" />
    @endif
</x-ui.card>
