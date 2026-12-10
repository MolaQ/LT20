{{--
    Pasek „Na żywo” na stronie głównej (08.12.2026): wynik i minuta meczu Lecha oraz ostatnie zmiany (najpierw z udziałem
    gracza), z przejściem do Studia. Dane z live/state.json i plików rozgrywek (App\Support\LiveFeed), bez zapytań do PHP;
    poza meczem pasek jest ukryty.
--}}
<a href="{{ \App\Support\Modules::enabled(\App\Support\Modules::LIVE_STUDIO) ? route('live-studio') : route('my-live') }}" wire:navigate x-data="liveStrip({ me: @js(auth()->id()) })" x-show="state && state.live" x-cloak
    class="studio-strip group block overflow-hidden rounded-2xl text-white">
    <div class="flex items-center gap-3 px-4 py-3">
        <span class="live-dot size-2.5 shrink-0 rounded-full bg-red-500"></span>
        <span class="min-w-0">
            <span class="block text-[11px] font-bold uppercase tracking-widest text-white/70">{{ __('Live') }} · <span x-text="state ? state.matchday.phase_label : ''"></span></span>
            <span class="block truncate font-display text-lg font-bold" x-text="state ? state.matchday.line : ''"></span>
        </span>
        <span class="ms-auto shrink-0 rounded-lg bg-red-500 px-2 py-0.5 text-sm font-bold tabular-nums" x-show="minute()" x-text="minute()"></span>
        <span class="shrink-0 text-sm font-semibold text-white/80 group-hover:text-white">{{ __('Live studio') }} →</span>
    </div>
    <ul x-show="events.length" class="space-y-1 border-t border-white/10 px-4 py-2 text-sm">
        <template x-for="e in events" :key="e.id">
            <li class="flex gap-2 truncate" :class="e.mine ? 'font-semibold' : 'text-white/75'">
                <span x-text="e.type === 'bonus_lost' ? '🛡️' : '⚽'"></span><span class="truncate" x-text="e.text ? `${e.title} · ${e.text}` : e.title"></span>
            </li>
        </template>
    </ul>
</a>
