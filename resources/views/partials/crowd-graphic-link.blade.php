{{--
    Przycisk „Grafika” (25.12.2026): pobiera typy kibiców na mecz jako post 1080×1350 (OgImageController::crowd),
    gotowy do wrzucenia na X, Instagram albo WhatsApp. Parametr: matchday. Opcjonalnie class (wygląd przycisku).
--}}
<a href="{{ route('og.crowd', ['matchday' => $matchday, 'pobierz' => 1]) }}" download
    class="{{ $class ?? 'inline-flex h-9 items-center gap-1.5 rounded-full border border-ui-line px-4 text-sm font-semibold transition hover:bg-ui-raised' }}"
    title="{{ __('Download the image for X, Instagram or WhatsApp') }}">
    <x-ui.icon name="arrow-down-tray" variant="micro" class="size-4" />
    <span>{{ __('Image to share') }}</span>
</a>
