{{--
    Dymek podpowiedzi dla nowych graczy (onboarding, 15.12.2026): krótka wskazówka nad krokiem typowania
    (wynik, skład, pytania). Widać go tylko u graczy, którzy mają mniej niż 3 typy, i tylko do kliknięcia
    „Rozumiem” (localStorage lt-coach-{id}). „Nie pokazuj podpowiedzi” chowa wszystkie naraz (lt-coach-off).
--}}
@props(['id', 'title', 'icon' => 'light-bulb', 'step' => null])

@php
    $user = auth()->user();
    $newcomer = $user && once(fn () => \App\Models\Tip::query()->where('user_id', $user->id)->count() < 3);
@endphp

@if ($newcomer)
    <div x-data="{ show: false, key: 'lt-coach-{{ $id }}' }"
        x-init="try { show = ! localStorage.getItem(key) && ! localStorage.getItem('lt-coach-off') } catch (e) {}"
        x-on:coach-off.window="show = false"
        x-show="show" x-cloak x-transition.opacity role="note"
        {{ $attributes->class('relative flex gap-3 rounded-2xl border border-amber-300/80 bg-amber-50 p-3.5 pe-10 text-sm text-amber-950 shadow-sm dark:border-amber-400/30 dark:bg-amber-400/10 dark:text-amber-50') }}>
        <span class="grid size-9 shrink-0 place-items-center rounded-full bg-amber-400 text-amber-950 shadow-sm">
            @if ($step)
                <span class="font-display text-base font-black">{{ $step }}</span>
            @else
                <x-ui.icon :name="$icon" class="size-5" />
            @endif
        </span>
        <div class="min-w-0">
            <p class="font-semibold">{{ $title }}</p>
            <p class="mt-0.5 text-amber-950/85 dark:text-amber-50/85">{{ $slot }}</p>
            <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs font-bold">
                <button type="button" class="underline-offset-2 hover:underline"
                    x-on:click="try { localStorage.setItem(key, '1') } catch (e) {} show = false">{{ __('Got it') }}</button>
                <button type="button" class="text-amber-900/70 underline-offset-2 hover:underline dark:text-amber-100/70"
                    x-on:click="try { localStorage.setItem('lt-coach-off', '1') } catch (e) {} $dispatch('coach-off')">{{ __('Do not show tips') }}</button>
            </div>
        </div>
        <button type="button" class="absolute end-2 top-2 rounded-full p-1.5 text-amber-900/60 transition hover:bg-amber-200/60 hover:text-amber-950 dark:text-amber-100/60 dark:hover:bg-amber-400/20"
            x-on:click="try { localStorage.setItem(key, '1') } catch (e) {} show = false" aria-label="{{ __('Close') }}">
            <x-ui.icon name="x-mark" variant="micro" />
        </button>
    </div>
@endif
