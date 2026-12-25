<?php

use App\Models\User;
use App\Rules\RealEmailDomain;
use App\Support\SocialLogin;
use App\Support\TeamRules;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * „Ostatni krok” po powrocie z Google lub X (App\Support\SocialLogin, 25.12.2026): nowy gracz nazywa drużynę
 * (imię i e-mail z serwisu, e-mail z X opcjonalny), a gdy adres z serwisu ma już drużyna, ale serwis go nie potwierdził,
 * gracz raz wpisuje hasło do tej drużyny i konta się łączą. Dane z serwisu czekają w sesji (SocialLogin::PENDING).
 */
new class extends Component {
    public string $name = '';

    public string $teamName = '';

    public string $email = '';

    public bool $xMentions = true;

    public string $password = '';

    public function mount(): void
    {
        $pending = $this->pending();
        if (! $pending) {
            $this->redirectRoute('login', navigate: false);

            return;
        }

        $this->name = (string) $pending['name'];
        $this->email = (string) ($pending['email'] ?? '');
    }

    public function render(): View
    {
        return $this->view()->layout('layouts::auth')->title(__('Last step'));
    }

    /** @return array{provider: string, id: string, name: string, nickname: ?string, email: ?string, email_verified: bool, link_user_id: ?int}|null */
    private function pending(): ?array
    {
        $pending = session(SocialLogin::PENDING);

        return is_array($pending) && in_array($pending['provider'] ?? null, SocialLogin::PROVIDERS, true) ? $pending : null;
    }

    public function register(): void
    {
        $pending = $this->pending();
        if (! $pending || $pending['link_user_id']) {
            $this->redirectRoute('login', navigate: false);

            return;
        }

        $input = TeamRules::normalize(['team_name' => $this->teamName]);
        $this->teamName = (string) $input['team_name'];
        $emailLocked = $pending['email_verified'];

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'teamName' => TeamRules::name(),
            // E-mail potwierdzony przez serwis jest zablokowany; z Google zawsze wymagany, z X opcjonalny (decyzja 25.12.2026).
            'email' => $emailLocked ? [] : [
                $pending['provider'] === SocialLogin::X ? 'nullable' : 'required',
                'string', 'email', 'max:255', new RealEmailDomain, Rule::unique(User::class),
            ],
        ], [], ['teamName' => __('Team name'), 'email' => __('Email address')]);

        $user = SocialLogin::register(
            $pending,
            trim($this->name),
            $this->teamName,
            $emailLocked ? $pending['email'] : (trim($this->email) ?: null),
            $this->xMentions,
        );

        session()->forget(SocialLogin::PENDING);
        Auth::login($user, remember: true);
        session()->regenerate();

        $this->redirect($user->hasVerifiedEmail() ? route('home') : route('verification.notice'), navigate: false);
    }

    /** Adres należy do drużyny: hasło do niej łączy konto z serwisu (5 prób na minutę). */
    public function link(): void
    {
        $pending = $this->pending();
        $user = $pending && $pending['link_user_id'] ? User::find($pending['link_user_id']) : null;
        if (! $user) {
            $this->redirectRoute('login', navigate: false);

            return;
        }

        $key = 'social-link:' . $user->id . '|' . request()->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->addError('password', __('Too many attempts. Try again in :seconds seconds.', ['seconds' => RateLimiter::availableIn($key)]));

            return;
        }

        if (blank($user->password) || ! Hash::check($this->password, $user->password)) {
            RateLimiter::hit($key, 60);
            $this->reset('password');
            $this->addError('password', __('The provided password is incorrect.'));

            return;
        }

        RateLimiter::clear($key);
        SocialLogin::link($user, $pending['provider'], $pending['id'], $pending['nickname'], null);

        session()->forget(SocialLogin::PENDING);
        Auth::login($user, remember: true);
        session()->regenerate();

        $this->redirectIntended(route('home'), navigate: false);
    }

    /** Dane do widoku: serwis, @login, potwierdzony adres i drużyna, z którą łączymy. */
    #[Computed]
    public function info(): array
    {
        $pending = $this->pending() ?? ['provider' => SocialLogin::GOOGLE, 'nickname' => null, 'email' => null, 'email_verified' => false, 'link_user_id' => null];
        $linkUser = $pending['link_user_id'] ? User::find($pending['link_user_id']) : null;

        return [
            'provider' => $pending['provider'],
            'label' => SocialLogin::label($pending['provider']),
            'handle' => $pending['nickname'],
            'verifiedEmail' => $pending['email_verified'] ? $pending['email'] : null,
            'linkTeam' => $linkUser ? ($linkUser->team_name ?: $linkUser->name) : null,
        ];
    }
}; ?>

@php
    ['provider' => $provider, 'label' => $label, 'handle' => $handle, 'verifiedEmail' => $verifiedEmail, 'linkTeam' => $linkTeam] = $this->info;
@endphp

<div class="flex flex-col gap-5">
    {{-- Kto wraca z serwisu: inicjał, znaczek serwisu, imię i potwierdzony adres albo @login. --}}
    <div class="animate-ui-rise flex items-center gap-3 rounded-2xl bg-ui-raised p-3">
        <div class="relative size-11 shrink-0">
            <div aria-hidden="true" class="grid size-11 place-items-center rounded-full bg-ui-line text-base font-bold">{{ mb_strtoupper(mb_substr($name ?: '?', 0, 1)) }}</div>
            <span @class([
                'animate-ui-stamp absolute -bottom-1 -end-1 grid size-5 place-items-center rounded-full ring-2 ring-ui-raised',
                'bg-white' => $provider === 'google',
                'bg-[#0f1419] text-white' => $provider === 'x',
            ])>
                <x-social-icon :provider="$provider" @class(['size-3' => $provider === 'google', 'size-2.5' => $provider === 'x']) />
                <span class="sr-only">{{ $label }}</span>
            </span>
        </div>
        <div class="flex min-w-0 flex-col">
            <span class="truncate font-semibold">{{ $name ?: $label }}</span>
            <span class="flex min-w-0 items-center gap-1.5 text-sm text-ui-muted">
                @if ($verifiedEmail)
                    <span class="truncate">{{ $verifiedEmail }}</span>
                    <svg class="size-3.5 shrink-0" viewBox="0 0 24 24" role="img" aria-label="{{ __('Confirmed') }}"><circle cx="12" cy="12" r="11" class="fill-good-soft"/><path class="animate-ui-draw stroke-good" d="M7 12.5l3.2 3.2L17 9" fill="none" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                @elseif ($handle)
                    <span class="truncate">{{ '@' . $handle }} · {{ __('connected with :provider', ['provider' => $label]) }}</span>
                @else
                    <span class="truncate">{{ __('connected with :provider', ['provider' => $label]) }}</span>
                @endif
            </span>
        </div>
    </div>

    @if ($linkTeam)
        {{-- Adres z serwisu ma już drużyna: hasło łączy konta. --}}
        <div class="animate-ui-rise flex flex-col gap-1 text-center" style="animation-delay: 100ms">
            <x-auth-header :title="__('You already have a team on this address')"
                :description="__(':team already plays on this address. Confirm it is you and next time you will log in with :provider alone.', ['team' => $linkTeam, 'provider' => $label])" />
        </div>

        <form wire:submit="link" class="animate-ui-rise flex flex-col gap-4" style="animation-delay: 200ms">
            <x-ui.input wire:model="password" :label="__('Password')" type="password" required autocomplete="current-password" viewable />
            <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="link">{{ __('Connect and log in') }}</x-ui.button>
            <x-ui.button variant="ghost" :href="route('password.request')">{{ __('I forgot my password') }}</x-ui.button>
        </form>
    @else
        <div class="animate-ui-rise flex flex-col gap-1" style="animation-delay: 100ms">
            <h1 class="text-xl font-bold">{{ __('Last step: name your team') }}</h1>
            <p class="text-sm leading-relaxed text-ui-muted">
                @if ($verifiedEmail)
                    {{ __('Your email is already confirmed by :provider, so we will not send a code. No password needed.', ['provider' => $label]) }}
                @else
                    {{ __('You log in with :provider, no password needed.', ['provider' => $label]) }}
                @endif
            </p>
        </div>

        <form wire:submit="register" class="animate-ui-rise flex flex-col gap-4" style="animation-delay: 200ms"
            x-data="{ length: @js(mb_strlen($teamName)) }">
            <div class="flex flex-col gap-1">
                <x-ui.input wire:model="teamName" :label="__('Team name')" type="text" required minlength="3" maxlength="40" autofocus
                    :placeholder="__('Full team name')" x-on:input="length = $event.target.value.length" />
                <span class="flex justify-between gap-3 text-xs text-ui-muted">
                    <span>{{ __('Everyone sees it in the table. You can pick a crest later.') }}</span>
                    <span class="ui-num shrink-0" x-text="length + '/40'"></span>
                </span>
            </div>

            <div class="flex flex-col gap-1">
                <x-ui.input wire:model="name" :label="__('Your name')" type="text" required autocomplete="name" />
                <span class="text-xs text-ui-muted">{{ __('Taken from :provider, you can change it.', ['provider' => $label]) }}</span>
            </div>

            @unless ($verifiedEmail)
                <div class="flex flex-col gap-1">
                    <x-ui.input wire:model="email" type="email" autocomplete="email" placeholder="email@example.com"
                        :label="$provider === 'x' ? __('Email address (optional)') : __('Email address')" :required="$provider !== 'x'" />
                    <span class="text-xs text-ui-muted">
                        {{ $provider === 'x'
                            ? __('With an email you get a reminder before the matchday. You can also add it later in your profile.')
                            : __('We will send a 6-digit code, just like with a normal sign-up.') }}
                    </span>
                </div>
            @endunless

            @if ($provider === 'x' && $handle)
                <label class="flex cursor-pointer items-start gap-3 rounded-2xl border border-ui-line p-3">
                    <span class="flex flex-1 flex-col gap-0.5">
                        <span class="text-sm font-semibold">{{ __('Tag me on X') }}</span>
                        <span class="text-xs leading-relaxed text-ui-muted">{{ __('When your team makes the matchday graphic, we add :handle. You can turn it off in your profile.', ['handle' => '@' . $handle]) }}</span>
                    </span>
                    <input type="checkbox" wire:model="xMentions" class="mt-0.5 size-5 rounded border-ui-line accent-[var(--ui-club)]">
                </label>
            @endif

            <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="register">
                <span wire:loading.remove wire:target="register">{{ __('Create the team and play') }}</span>
                <span wire:loading wire:target="register">{{ __('Creating the team…') }}</span>
            </x-ui.button>
        </form>
    @endif

    <p class="text-center text-sm text-ui-muted">
        {{ __('Not your account?') }}
        <a class="font-semibold text-club" href="{{ route('login') }}">{{ __('Go back') }}</a>
    </p>
</div>
