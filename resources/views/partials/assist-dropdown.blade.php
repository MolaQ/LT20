{{--
    Rozwijana lista asystenta typowania: każda opcja z ikoną i krótkim wyjaśnieniem.
    Parametry: $model (wyrażenie Alpine, np. prefs.strategy), $menuKey (unikalny klucz otwartego menu),
    $options [wartość => [icon|battery, tone, label, hint]], $compact (węższy przycisk w wierszu rozgrywek).
--}}
@php
    $compact = $compact ?? false;
    $renderIcon = function (array $option, string $size) {
        return isset($option['battery'])
            ? view('components.battery', ['level' => $option['battery'][0], 'tone' => $option['battery'][1], 'title' => null, 'attributes' => new \Illuminate\View\ComponentAttributeBag()])->render()
            : view('components.ui.icon', ['name' => $option['icon'], 'variant' => 'mini', 'attributes' => new \Illuminate\View\ComponentAttributeBag(['class' => $size.' '.($option['tone'] ?? '')])])->render();
    };
@endphp
<div class="relative min-w-0" x-on:click.outside="menu === '{{ $menuKey }}' && (menu = null)" x-on:keydown.escape="menu = null">
    <button type="button" x-on:click="menu = menu === '{{ $menuKey }}' ? null : '{{ $menuKey }}'" :aria-expanded="menu === '{{ $menuKey }}'"
        class="flex h-9 w-full min-w-0 items-center gap-2 rounded-lg border border-ui-line bg-ui-surface px-2.5 text-left text-[13px] font-semibold shadow-sm transition hover:border-club/40">
        @foreach ($options as $value => $option)
            <span x-show="{{ $model }} === '{{ $value }}'" class="flex min-w-0 flex-1 items-center gap-2">
                <span class="grid w-5 shrink-0 place-items-center">{!! $renderIcon($option, 'size-4') !!}</span>
                <span class="truncate">{{ $option['label'] }}</span>
            </span>
        @endforeach
        <x-ui.icon name="chevron-down" variant="micro" class="size-4 text-ui-muted transition" ::class="menu === '{{ $menuKey }}' && 'rotate-180'" />
    </button>
    <div x-show="menu === '{{ $menuKey }}'" x-transition.opacity.duration.100ms x-cloak role="listbox"
        class="absolute end-0 top-full z-30 mt-1 w-full {{ $compact ? 'min-w-64' : '' }} rounded-xl border border-ui-line bg-ui-surface p-1 shadow-xl">
        @foreach ($options as $value => $option)
            <button type="button" role="option" :aria-selected="{{ $model }} === '{{ $value }}'" x-on:click="{{ $model }} = '{{ $value }}'; menu = null"
                class="grid w-full grid-cols-[1.5rem_1fr_1rem] items-center gap-2.5 rounded-lg px-2.5 py-2 text-left transition hover:bg-ui-raised"
                :class="{{ $model }} === '{{ $value }}' && 'bg-club/10'">
                <span class="grid place-items-center">{!! $renderIcon($option, 'size-5') !!}</span>
                <span class="min-w-0">
                    <span class="block text-sm font-semibold">{{ $option['label'] }}</span>
                    <span class="block text-[11px] leading-snug text-ui-muted">{{ $option['hint'] }}</span>
                </span>
                <span class="grid place-items-center"><x-ui.icon name="check" variant="micro" class="size-4 text-club" x-show="{{ $model }} === '{{ $value }}'" /></span>
            </button>
        @endforeach
    </div>
</div>
