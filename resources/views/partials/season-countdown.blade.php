{{--
    Odliczanie do nowego sezonu na stronie głównej (App\Support\SeasonLaunch, 15.12.2026): widać je najwcześniej
    45 dni przed pierwszym meczem nowego sezonu. Gość dostaje przycisk zapisu, gracz zaproszenie znajomych.
--}}
@php $launch = \App\Support\SeasonLaunch::countdown(); @endphp

@if ($launch)
    <section class="relative overflow-hidden rounded-2xl bg-linear-to-r from-[#061331] via-[#0b2f74] to-[#1d4ed8] px-5 py-4 text-white shadow-sm"
        x-data="{ end: {{ $launch['at']->getTimestampMs() }}, left: [0, 0, 0, 0], timer: null,
            init() { this.tick(); this.timer = setInterval(() => this.tick(), 1000) },
            destroy() { clearInterval(this.timer) },
            tick() { const s = Math.max(0, Math.floor((this.end - Date.now()) / 1000)); this.left = [Math.floor(s / 86400), Math.floor(s % 86400 / 3600), Math.floor(s % 3600 / 60), s % 60] } }">
        <div class="ui-stripes pointer-events-none absolute inset-0 opacity-50"></div>
        <div class="relative flex flex-wrap items-center justify-between gap-4">
            <div class="min-w-0">
                <p class="text-xs font-bold uppercase tracking-widest text-amber-300">{{ __(':season starts in', ['season' => $launch['season']->title]) }}</p>
                <p class="text-sm text-blue-100/90">{{ __('First match: :date', ['date' => $launch['at']->translatedFormat('l, j F, H:i')]) }}</p>
            </div>
            <div class="flex items-center gap-1.5" aria-live="off">
                @foreach ([__('days'), __('hrs'), __('min'), __('sec')] as $i => $unit)
                    <div class="min-w-14 rounded-xl bg-white/12 px-2 py-1.5 text-center ring-1 ring-white/20">
                        <div class="ui-num font-display text-2xl font-bold leading-none tabular-nums" x-text="String(left[{{ $i }}]).padStart(2, '0')">--</div>
                        <div class="mt-0.5 text-[10px] font-bold uppercase tracking-wider text-blue-100/80">{{ $unit }}</div>
                    </div>
                @endforeach
            </div>
            @guest
                <a href="{{ route('register') }}" class="inline-flex items-center gap-1.5 rounded-full bg-amber-400 px-5 py-2.5 text-sm font-black uppercase tracking-wide text-[#0b2f74] shadow transition hover:-translate-y-0.5">{{ __('Join for free') }}</a>
            @else
                <a href="{{ route('support') }}#zapros" wire:navigate class="inline-flex items-center gap-1.5 rounded-full bg-white/15 px-5 py-2.5 text-sm font-bold ring-1 ring-white/30 transition hover:bg-white/25">
                    <x-ui.icon name="user-plus" variant="micro" /> {{ __('Invite friends for the new season') }}
                </a>
            @endguest
        </div>
    </section>
@endif
