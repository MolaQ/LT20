{{--
    Przycisk „przytrzymaj, żeby potwierdzić” (20.12.2026) do akcji, których nie da się cofnąć: zwykłe stuknięcie nic nie usuwa,
    trzeba przytrzymać ok. sekundy (pasek wypełnia przycisk). Akcja w zdarzeniu held: <x-ui.hold-btn x-on:held="$wire.delete()">.
    Chroni przed przypadkowym stuknięciem na telefonie, zwłaszcza gdy okno potwierdzenia otwiera się w miejscu palca.
--}}
@props(['duration' => 1000, 'icon' => 'trash'])

<div class="flex flex-col items-end gap-1" x-data="uiHold(@js((int) $duration))">
    <button type="button" x-ref="hold" {{ $attributes->class('relative inline-flex h-10 shrink-0 select-none items-center justify-center gap-1.5 overflow-hidden whitespace-nowrap rounded-xl bg-bad px-4 text-sm font-semibold text-white transition [-webkit-touch-callout:none] [touch-action:manipulation] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-bad') }}
        @pointerdown="start($event)" @pointerup="stop()" @pointerleave="stop()" @pointercancel="stop()" @contextmenu.prevent
        @keydown.enter.prevent="! $event.repeat && start($event)" @keyup.enter="stop()" @keydown.space.prevent="! $event.repeat && start($event)" @keyup.space="stop()"
        :disabled="busy" :aria-label="@js(trim(strip_tags((string) $slot)).' · '.__('Hold to confirm'))">
        <span class="absolute inset-y-0 start-0 bg-black/25" :style="`width: ${progress * 100}%`" aria-hidden="true"></span>
        <span class="relative inline-flex items-center gap-1.5">
            @if ($icon)<x-ui.icon :name="$icon" variant="mini" class="size-4" />@endif
            {{ $slot }}
        </span>
    </button>
    <span class="text-xs text-ui-muted" :class="hint && 'font-semibold text-bad'" aria-live="polite">{{ __('Hold to confirm') }}</span>
</div>
