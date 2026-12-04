{{--
    Znak odpowiedzi na pytanie w poradniku, jak w wynikach (x-question-sides): miecze (atak) albo tarcza (obrona) w kolorach
    stron, w rogu zielone kółko z ✓ (trafione) albo czerwone z ✕ (pudło); pominięte to pusty kafelek ze znakiem zapytania.
    zeroed: zestaw wyzerowany pudłem, ikona szara (--q-zero), oznaczenie zostaje.
    mark: attack, defense, miss-attack, miss-defense, skip.
--}}
@props(['mark', 'small' => false, 'zeroed' => false])

@php
    $side = str_ends_with($mark, 'defense') ? 'defense' : 'attack';
    $icon = $side === 'defense' ? 'shield' : 'swords';
    $miss = str_starts_with($mark, 'miss');
    $box = $small ? 'size-5 rounded' : 'size-8 rounded-lg';
    $glyph = $small ? 'size-3' : 'size-4';
    $badge = $small ? 'size-2.5 -right-1 -top-1' : 'size-3.5 -right-1.5 -top-1.5';
    $title = $miss ? ($side === 'defense' ? __('miss, defence') : __('miss, attack')) : ($side === 'defense' ? __('hit, defence') : __('hit, attack'));
@endphp

@if ($mark === 'skip')
    <span {{ $attributes->class([$box, 'grid shrink-0 place-items-center border-[1.5px] border-dashed border-ui-muted/60 font-bold text-ui-muted', 'text-[10px]' => $small, 'text-sm' => ! $small]) }} title="{{ __('skipped') }}">?</span>
@else
    <span {{ $attributes->class([$box, 'relative grid shrink-0 place-items-center text-white shadow-sm']) }} style="background: {{ $zeroed ? 'var(--q-zero)' : 'var(--q-'.$side.')' }}" title="{{ $title }}">
        <x-ui.icon :name="$icon" variant="micro" :class="$glyph" />
        <span class="{{ $badge }} absolute grid place-items-center rounded-full ring-2 ring-ui-surface {{ $miss ? 'bg-red-600' : 'bg-emerald-500' }}">
            <x-ui.icon :name="$miss ? 'x-mark' : 'check'" variant="micro" class="{{ $small ? 'size-2' : 'size-2.5' }} text-white" />
        </span>
    </span>
@endif
