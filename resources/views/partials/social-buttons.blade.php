{{--
    Przyciski „Kontynuuj z Google / X” nad formularzem logowania i rejestracji (App\Support\SocialLogin, 25.12.2026).
    Widoczne tylko serwisy z kluczami (X także z włączonym modułem). Po dotknięciu przycisk pokazuje kółko ładowania,
    bo przejście do serwisu trwa chwilę. Duże, do kciuka (50 px), pod nimi kreska „albo e-mailem”.
--}}
@php $providers = \App\Support\SocialLogin::available(); @endphp

@if ($providers)
    <div class="flex flex-col gap-2.5" x-data="{ going: null }" x-on:pageshow.window="going = null">
        @foreach ($providers as $provider)
            <a href="{{ route('social.redirect', $provider) }}" x-on:click="going = @js($provider)"
                :aria-busy="going === @js($provider)" style="animation-delay: {{ 60 * ($loop->index + 1) }}ms"
                @class([
                    'animate-ui-rise inline-flex h-[50px] w-full items-center justify-center gap-2.5 rounded-2xl text-base font-semibold transition active:scale-[.97] focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-gold',
                    'border border-ui-line bg-ui-surface text-ui-ink hover:bg-ui-raised' => $provider === 'google',
                    'bg-[#0f1419] text-white hover:bg-black dark:border dark:border-white/15' => $provider === 'x',
                ])>
                <span x-show="going !== @js($provider)" class="inline-flex items-center gap-2.5">
                    <x-social-icon :provider="$provider" @class(['size-5' => $provider === 'google', 'size-[17px]' => $provider === 'x']) />
                    {{ __('Continue with :provider', ['provider' => \App\Support\SocialLogin::label($provider)]) }}
                </span>
                <span x-show="going === @js($provider)" x-cloak class="inline-flex items-center gap-2.5">
                    <svg class="size-[18px] animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".25" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                    {{ __('Connecting to :provider…', ['provider' => \App\Support\SocialLogin::label($provider)]) }}
                </span>
            </a>
        @endforeach
        <p class="text-center text-xs leading-relaxed text-ui-muted">{{ __('First time? We create your account right away and only ask for your team name.') }}</p>
    </div>

    <div class="flex items-center gap-3 text-xs font-bold uppercase tracking-wider text-ui-muted">
        <span class="h-px flex-1 bg-ui-line"></span>{{ __('or with email') }}<span class="h-px flex-1 bg-ui-line"></span>
    </div>
@endif
