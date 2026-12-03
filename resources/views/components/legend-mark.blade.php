{{--
    Subtelny znaczek bota-legendy (Bot::legendIds: co najmniej jedno trofeum Hall of Fame): mała przygaszona złota gwiazdka.
    Użycie: <x-legend-mark /> (np. w champion-trophies albo na profilu bota).
--}}
@props(['size' => 11])
<span {{ $attributes->class('inline-flex shrink-0 align-middle text-amber-500/70 dark:text-amber-300/70') }} title="{{ __('Legend: a bot with trophies') }}">
    <svg width="{{ $size }}" height="{{ $size }}" viewBox="0 0 20 20" fill="currentColor" role="img" aria-label="{{ __('Legend: a bot with trophies') }}">
        <path d="M10 1.5l2.6 5.3 5.9.9-4.25 4.1 1 5.8L10 14.8l-5.25 2.8 1-5.8L1.5 7.7l5.9-.9z" />
    </svg>
</span>
