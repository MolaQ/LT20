{{--
    Zaproszenie dla gości na stronie głównej (15.12.2026, przed sezonem 2): ruch z mediów społecznościowych (karuzela,
    filmik, Threads) trafia najpierw tutaj, więc zaraz pod banerem gość widzi, czym jest gra, trzy kroki, liczby z gry,
    najbliższy mecz i jeden wyraźny przycisk zapisu. Zalogowani gracze tego nie widzą. Zmienna: $matchday (najbliższa kolejka).
--}}
@php
    $numbers = \App\Support\HomeStats::numbers();
    $next = isset($matchday) && $matchday && $matchday->status !== \App\Enums\MatchdayStatus::Played && $matchday->kickoff_at?->isFuture() ? $matchday : null;
@endphp

<section class="lech-banner relative overflow-hidden rounded-2xl px-5 py-6 text-white sm:px-8 sm:py-8">
    <div class="pointer-events-none absolute -right-16 -top-16 size-72 rounded-full bg-lech-500/25 blur-3xl"></div>
    <div class="ui-stripes pointer-events-none absolute inset-0 opacity-60"></div>
    <div class="relative grid gap-6 lg:grid-cols-[1.25fr_1fr] lg:items-center">
        <div class="space-y-4">
            <span class="inline-flex items-center gap-2 rounded-full bg-white/15 px-3 py-1 text-xs font-bold uppercase tracking-widest text-lech-100">
                <x-ui.icon name="sparkles" variant="micro" class="size-3.5 text-(--club-accent)" /> {{ __('Free game for Lech fans') }}
            </span>
            <h2 class="font-display text-2xl font-bold leading-tight tracking-tight sm:text-3xl">{{ __('Tip Lech. Pick your squad. Win trophies.') }}</h2>
            <ol class="grid gap-2 sm:grid-cols-3">
                @foreach ([
                    ['pencil-square', __('Tip the score'), __('one tip before the match')],
                    ['user-group', __('Pick your players'), __('goals and clean sheets count')],
                    ['bolt', __('Play duels'), __('five matches every matchday')],
                ] as $index => [$icon, $title, $hint])
                    <li class="flex items-center gap-2.5 rounded-xl bg-white/10 px-3 py-2.5 ring-1 ring-white/15">
                        <span class="grid size-8 shrink-0 place-items-center rounded-full bg-(--club-accent) font-display text-sm font-black text-(--club-deep)">{{ $index + 1 }}</span>
                        <span class="min-w-0 leading-tight">
                            <span class="block text-sm font-bold">{{ $title }}</span>
                            <span class="block text-[11px] text-lech-100">{{ $hint }}</span>
                        </span>
                    </li>
                @endforeach
            </ol>
            <div class="flex flex-wrap items-center gap-3 pt-1">
                <a href="{{ route('register') }}" class="inline-flex items-center gap-2 rounded-full bg-(--club-accent) px-6 py-3 text-sm font-black uppercase tracking-wide text-(--club-deep) shadow-lg transition hover:-translate-y-0.5 hover:shadow-xl">
                    {{ __('Join for free') }} <x-ui.icon name="arrow-right" variant="micro" />
                </a>
                <a href="{{ route('howto') }}" wire:navigate class="inline-flex items-center gap-1.5 rounded-full border border-white/30 px-5 py-3 text-sm font-bold transition hover:bg-white/10">
                    <x-ui.icon name="play" variant="micro" /> {{ __('How to play in 3 minutes') }}
                </a>
                <a href="{{ route('login') }}" wire:navigate class="text-sm font-semibold text-lech-100 underline-offset-2 hover:text-white hover:underline">{{ __('Have an account? Log in') }}</a>
            </div>
        </div>

        <div class="space-y-3">
            @if ($next)
                <div class="flex items-center gap-3 rounded-xl bg-black/25 p-3 ring-1 ring-white/15">
                    <x-ui.icon name="calendar-days" class="size-7 shrink-0 text-(--club-accent)" />
                    <div class="min-w-0 leading-tight">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-lech-200">{{ __('Next match') }}</p>
                        <p class="truncate font-display text-lg font-bold">{{ $next->opponent }}</p>
                        <p class="text-xs text-lech-100">{{ $next->kickoff_at->translatedFormat('l, j F, H:i') }} · {{ __('Join now and tip it') }}</p>
                    </div>
                </div>
            @endif
            <dl class="grid grid-cols-2 gap-2">
                @foreach ($numbers as $number)
                    <div class="rounded-xl bg-white/10 px-3 py-2.5 ring-1 ring-white/15">
                        <dt class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wider text-lech-200"><x-ui.icon :name="$number['icon']" variant="micro" class="size-3.5" /> {{ $number['label'] }}</dt>
                        <dd class="ui-num mt-0.5 font-display text-2xl font-bold">{{ number_format($number['value'], 0, ',', ' ') }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>
    </div>
</section>
