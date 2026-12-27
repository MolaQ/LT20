{{--
    Menu „Więcej”: strony jako kafelki z ikonami (siatka bez przewijania), konto, motyw (małe przyciski z ikonami),
    instalacja aplikacji i na samym dole język (przyciski z flagami, zmienia się rzadko).
    Na telefonie pod spodem panel z rywalami i newsami ($extra). „Panel” widzą tylko osoby z dostępem do panelu.
--}}
@props(['extra' => null])

@php
    $links = [
        [route('my-stats'), 'chart-bar', __('My stats')],
        [route('leagues'), 'user-group', __('Private leagues')],
        [route('awards'), 'sparkles', __('Race for the awards')],
        [route('hall-of-fame'), 'trophy', __('Hall of Fame')],
        [route('history'), 'clock', __('History')],
        [route('pennant'), 'flag', __('Blue pennant')],
        [route('stars'), 'star', __('Stars')],
        [route('support'), 'heart', __('Support and premium')],
        [route('howto'), 'academic-cap', __('Guide for beginners')],
        [route('rules'), 'book-open', __('Rules')],
        [route('faq'), 'question-mark-circle', __('FAQ')],
        [route('messages'), 'envelope', __('Messages')],
    ];
    $links = \App\Support\Modules::links($links);
    if (\App\Support\Friendlies::on()) {
        array_splice($links, 2, 0, [[route('friendlies'), 'hand-raised', __('Friendlies')]]);
    }
    if (auth()->user()?->roles->isNotEmpty()) {
        $links[] = [route('support').'#zapros', 'user-plus', __('Invite fans')];
    }
    if (auth()->check()) {
        // Pierwsze kroki (16.12.2026): lista startowa zawsze pod ręką, także po „Ukryj” (strona główna z ?kroki=1).
        $links[] = [route('home', ['kroki' => 1]), 'sparkles', __('First steps')];
        $links[] = [route('profile.edit'), 'cog', __('Settings')];
    }
    if (auth()->user()?->can(\App\Enums\Permission::DashboardAccess->value)) {
        $links[] = [route('dashboard'), 'squares-2x2', __('Dashboard')];
    }
    // Moja drużyna: w trakcie meczu „{drużyna} gra” z kropką na żywo, potem ostatnie spotkania (App\Support\LiveTeam).
    $teamLink = \App\Support\LiveTeam::link(auth()->user());
    $themes = ['system' => ['device-phone-mobile', __('Phone')], 'light' => ['sun', __('Light')], 'dark' => ['moon', __('Dark')]];
@endphp

<x-ui.sheet name="more" :title="__('More')">
    @if ($teamLink)
        <a href="{{ $teamLink['url'] }}" wire:navigate
            @class(['flex items-center gap-3 rounded-xl px-3 py-3 text-sm font-semibold transition',
                'live-sweep text-white' => $teamLink['live'],
                'border border-ui-line hover:border-club/40 hover:bg-ui-raised' => !$teamLink['live']])>
            @if ($teamLink['live'])
                <span class="live-dot size-3 shrink-0 rounded-full bg-red-500"></span>
            @else
                <x-ui.icon name="clock" variant="mini" class="size-5 text-club" />
            @endif
            <span class="min-w-0 flex-1 truncate">{{ $teamLink['label'] }}</span>
            @if ($teamLink['live'])
                <span class="shrink-0 font-display text-xs font-bold tracking-[.12em]">{{ __('LIVE') }}</span>
            @endif
        </a>
    @endif
    <nav class="grid grid-cols-2 gap-2 sm:grid-cols-3" aria-label="{{ __('More') }}">
        <x-coffee-button variant="tile" />
        @foreach ($links as [$href, $icon, $label])
            <a href="{{ $href }}" wire:navigate
                class="group flex items-center gap-2.5 rounded-xl border border-ui-line px-3 py-2.5 text-sm font-medium transition hover:border-club/40 hover:bg-ui-raised">
                <x-ui.icon :name="$icon" variant="mini" class="size-5 text-club transition-transform duration-200 motion-safe:group-hover:scale-110" />
                <span class="leading-tight">{{ $label }}</span>
            </a>
        @endforeach
    </nav>

    {{-- Konto: wylogowanie albo logowanie i rejestracja. --}}
    <div class="flex flex-wrap items-center gap-2">
        @auth
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <x-ui.btn type="submit" size="sm" variant="ghost" icon="arrow-right-start-on-rectangle" class="text-bad">{{ __('Log out') }}</x-ui.btn>
            </form>
        @else
            <x-ui.btn size="sm" variant="primary" icon="arrow-right-end-on-rectangle" :href="route('login')">{{ __('Log in') }}</x-ui.btn>
            @if (Route::has('register'))
                <x-ui.btn size="sm" icon="user-plus" :href="route('register')">{{ __('Register') }}</x-ui.btn>
            @endif
        @endauth
    </div>

    {{--
        Instalacja na ekranie telefonu: Android/Chrome przez okno przeglądarki, iPhone i iPad przez „Udostępnij”,
        Android bez okna instalacji przez menu przeglądarki, a w przeglądarce Messengera/Facebooka najpierw „Otwórz w Chrome”.
    --}}
    <div x-data="uiInstall" x-show="canInstall || ios || noPrompt" x-cloak class="flex items-center gap-3 rounded-xl bg-ui-raised/70 px-3 py-2.5">
        <img src="{{ asset(config('club.icon') ?: 'images/icon-192.png') }}" alt="{{ \App\Support\Seo::brand() }}" title="{{ \App\Support\Seo::brand() }}" class="size-9 rounded-lg">
        <div class="min-w-0 flex-1 text-xs">
            <span class="block text-sm font-semibold">{{ __('Install the app') }}</span>
            <span x-show="ios" class="text-ui-muted">{{ __('Tap Share, then “Add to Home Screen”.') }}</span>
            <span x-show="canInstall" class="text-ui-muted">{{ __('One tap from your home screen, works offline.') }}</span>
            <span x-show="noPrompt && inApp" class="text-ui-muted">{{ __('Open this page in Chrome (menu ⋮, “Open in browser”), then install it from there.') }}</span>
            <span x-show="noPrompt && !inApp" class="text-ui-muted">{{ __('Open the browser menu ⋮ and choose “Install app” or “Add to Home screen”.') }}</span>
        </div>
        <x-ui.btn x-show="canInstall" size="sm" variant="primary" @click="install()">{{ __('Install') }}</x-ui.btn>
    </div>

    {{-- Motyw i język w jednym rzędzie na dole: zmienia się je rzadko. --}}
    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-ui-line pt-3">
        <div x-data="uiTheme" class="flex items-center gap-1" role="radiogroup" aria-label="{{ __('Theme') }}">
            @foreach ($themes as $mode => [$icon, $label])
                <button type="button" role="radio" @click="set(@js($mode))" :aria-checked="mode === @js($mode)"
                    title="{{ $label }}" aria-label="{{ $label }}"
                    class="flex size-9 items-center justify-center rounded-lg transition"
                    :class="mode === @js($mode) ? 'bg-ui-raised text-club' : 'text-ui-muted hover:bg-ui-raised hover:text-ui-ink'">
                    <x-ui.icon :name="$icon" variant="mini" class="size-5" />
                </button>
            @endforeach
        </div>

        <div class="flex items-center gap-1" aria-label="{{ __('Language') }}">
            @foreach (config('club.locales') as $code => $name)
                <form method="POST" action="{{ route('locale.switch', $code) }}">
                    @csrf
                    <button type="submit" title="{{ $name }}" @if (app()->getLocale() === $code) aria-current="true" @endif
                        @class([
                            'flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-xs font-medium transition',
                            'bg-ui-raised text-ui-ink' => app()->getLocale() === $code,
                            'text-ui-muted hover:bg-ui-raised hover:text-ui-ink' => app()->getLocale() !== $code,
                        ])>
                        <x-flag :code="$code" />{{ strtoupper($code) }}
                    </button>
                </form>
            @endforeach
        </div>
    </div>

    @if ($extra)
        <div class="xl:hidden">{{ $extra }}</div>
    @endif
</x-ui.sheet>
