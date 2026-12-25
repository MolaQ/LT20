{{--
    Stopka każdej strony (layouts::shell), w stylu jokerpila.pl: ciemny granat na całą szerokość. U góry logo z hasłem,
    linki „Na skróty” i Wiadomości do administratora; na dole prawa autorskie, licznik odwiedzin (pages::home.visit-counter,
    odświeżany co 15 s) i stała karta twórcy gry (App\Support\Engine).
--}}
@php
    $brand = config('club.brand.prefix').config('club.brand.suffix');
    $links = [
        [route('typer'), __('Lech Poznań predictor')],
        [route('howto'), __('Guide for beginners')],
        [route('rules'), __('Rules')],
        [route('faq'), __('FAQ')],
        [route('support'), __('Support and premium')],
        [route('awards'), __('Race for the awards')],
        [route('hall-of-fame'), __('Hall of Fame')],
        [route('history'), __('History')],
        [route('stars'), __('Stars')],
        [route('rivals'), __('Rivals of :club', ['club' => config('club.short_name', 'Lech')])],
        [route('widget'), __('Widget for fan websites')],
        [route('system'), __('System information')],
    ];
    $links = \App\Support\Modules::links($links);
@endphp

<footer class="relative mt-10 overflow-hidden text-sm text-white/70"
    style="background-image: linear-gradient(160deg, var(--theme-bar-from, #0b1f4d), var(--theme-bar-to, #061331) 60%, color-mix(in srgb, var(--theme-bar-to, #061331) 35%, #000))">
    <div class="px-4 pb-28 pt-10 lg:px-10 lg:pb-8">
        <div class="grid gap-10 md:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)]">
            <div class="flex items-center gap-4">
                <img src="{{ asset(config('club.logo')) }}" alt="{{ \App\Support\Seo::brand() }}" title="{{ \App\Support\Seo::brand() }}" width="56" height="56" loading="lazy" class="size-14 object-contain">
                <div>
                    <p class="text-2xl font-semibold text-white">{{ $brand }}</p>
                    {{-- Opis gry z panelu „Klub i marka” (club.tagline, 16.12.2026) --}}
                    <p class="text-sm">{{ filled(config('club.tagline')) ? config('club.tagline') : __('An unofficial tipping game for Lech Poznań fans.') }}</p>
                    {{-- Profile w mediach społecznościowych (Seo::socials, .env CLUB_*_URL) --}}
                    @if ($socials = \App\Support\Seo::socials())
                        <ul class="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-xs font-semibold">
                            @foreach ($socials as $network => $url)
                                <li><a href="{{ $url }}" target="_blank" rel="noopener me" class="text-white/80 underline-offset-2 hover:text-white hover:underline">{{ ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'x' => 'X', 'youtube' => 'YouTube', 'tiktok' => 'TikTok', 'linkedin' => 'LinkedIn', 'whatsapp' => 'WhatsApp'][$network] ?? ucfirst($network) }}</a></li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>

            <div>
                <p class="mb-3 text-xs font-semibold uppercase tracking-wider text-white/50">{{ __('Shortcuts') }}</p>
                <ul class="grid grid-cols-2 gap-x-4 gap-y-1.5">
                    @foreach ($links as [$href, $label])
                        <li><a href="{{ $href }}" wire:navigate class="inline-block py-0.5 transition hover:text-white">{{ $label }}</a></li>
                    @endforeach
                </ul>
            </div>

            <div>
                <p class="mb-3 text-xs font-semibold uppercase tracking-wider text-white/50">{{ __('Contact') }}</p>
                {{-- Kawka i wiadomości: przyciski tej samej szerokości i wysokości --}}
                <div class="flex flex-col gap-3 md:max-w-xs">
                <x-coffee-button class="h-11 w-full" />
                <a href="{{ route('messages') }}" wire:navigate
                    class="inline-flex h-11 w-full items-center gap-2 rounded-full bg-white/10 px-3.5 font-medium text-white ring-1 ring-white/15 transition hover:bg-white/15">
                    <x-ui.icon name="envelope" variant="micro" class="size-4" />
                    {{ __('Write to the administrator') }}
                </a>
                </div>
            </div>
        </div>

        <div class="mt-10 flex flex-col gap-4 border-t border-white/10 pt-6 text-xs sm:flex-row sm:items-center sm:justify-between">
            <div class="space-y-1">
                <p><span class="text-white/90">&copy; {{ now()->year }} {{ $brand }}</span></p>
            </div>
            <livewire:pages::home.visit-counter />
            {{--
                Karta twórcy gry (10.12.2026): stała część stopki z App\Support\Engine (kod, nie ustawienia), ze zdjęciem (albo inicjałami),
                podpisem „Twórca gry” i przyciskiem LinkedIn; klub nie może jej zmienić ani ukryć (test EngineFooterTest).
            --}}
            <div data-engine-author class="flex shrink-0 items-center gap-3 self-stretch rounded-full bg-white/[0.06] py-1.5 ps-1.5 pe-2 ring-1 ring-white/[0.12] sm:self-auto">
                @if (is_file(public_path(\App\Support\Engine::AUTHOR_PHOTO)))
                    <img src="{{ asset(\App\Support\Engine::AUTHOR_PHOTO) }}" alt="{{ \App\Support\Engine::AUTHOR }}" title="{{ \App\Support\Engine::AUTHOR }}" width="36" height="36" loading="lazy" class="size-9 rounded-full object-cover ring-2 ring-amber-400/70">
                @else
                    <span class="grid size-9 place-items-center rounded-full bg-gradient-to-br from-amber-300 to-amber-600 text-sm font-black text-[#0b1f4d]" aria-hidden="true">{{ \App\Support\Engine::AUTHOR_INITIALS }}</span>
                @endif
                <span class="leading-tight">
                    <span class="block text-sm font-bold text-white">{{ \App\Support\Engine::AUTHOR }}</span>
                    <span class="block text-[11px]">{{ __('Game creator') }}</span>
                </span>
                @if (filled(\App\Support\Engine::AUTHOR_LINKEDIN))
                    <a href="{{ \App\Support\Engine::AUTHOR_LINKEDIN }}" target="_blank" rel="noopener author"
                        class="ms-auto inline-flex items-center gap-1.5 rounded-full bg-[#0a66c2] px-3 py-1.5 text-xs font-bold text-white transition hover:brightness-110"
                        aria-label="{{ __(':name on LinkedIn', ['name' => \App\Support\Engine::AUTHOR]) }}">
                        <svg viewBox="0 0 24 24" class="size-3.5" fill="currentColor" aria-hidden="true"><path d="M20.45 20.45h-3.56v-5.57c0-1.33-.02-3.04-1.85-3.04-1.85 0-2.14 1.45-2.14 2.94v5.67H9.34V9h3.41v1.56h.05c.48-.9 1.64-1.85 3.37-1.85 3.6 0 4.27 2.37 4.27 5.46v6.28zM5.34 7.43a2.06 2.06 0 1 1 0-4.13 2.06 2.06 0 0 1 0 4.13zM7.12 20.45H3.56V9h3.56v11.45zM22.22 0H1.77C.79 0 0 .77 0 1.73v20.54C0 23.23.79 24 1.77 24h20.45c.98 0 1.78-.77 1.78-1.73V1.73C24 .77 23.2 0 22.22 0z"/></svg>
                        LinkedIn
                    </a>
                @endif
            </div>
        </div>
        @if (filled(\App\Support\Engine::NAME))
            <p class="mt-4 border-t border-white/[0.06] pt-3 text-center text-[11px] text-white/45">
                {{ __('Powered by') }}
                @if (filled(\App\Support\Engine::URL))
                    <a href="{{ \App\Support\Engine::URL }}" target="_blank" rel="noopener" class="font-bold text-white/75 hover:text-white">{{ \App\Support\Engine::NAME }} v{{ \App\Support\Engine::VERSION }}</a>
                @else
                    <b class="text-white/75">{{ \App\Support\Engine::NAME }} v{{ \App\Support\Engine::VERSION }}</b>
                @endif
            </p>
        @endif
    </div>
</footer>
