<?php

use App\Models\LoginAccount;
use App\Support\Audit;
use App\Support\SocialLogin;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Sposoby logowania w ustawieniach (Bezpieczeństwo, 25.12.2026, App\Support\SocialLogin): Google i X z przyciskiem
 * Połącz albo Odłącz. Zawsze musi zostać jeden sposób: hasło albo inne połączone konto. X widać tylko przy
 * włączonym module (połączenie to płatny odczyt API X); konto X połączone wcześniej da się zawsze odłączyć.
 */
new class extends Component {
    /** @return list<array{provider: string, label: string, account: ?LoginAccount}> */
    #[Computed]
    public function rows(): array
    {
        $accounts = Auth::user()->loginAccounts()->get()->keyBy('provider');

        return collect(SocialLogin::PROVIDERS)
            ->filter(fn (string $provider) => SocialLogin::enabled($provider) || $accounts->has($provider))
            ->map(fn (string $provider) => ['provider' => $provider, 'label' => SocialLogin::label($provider), 'account' => $accounts->get($provider)])
            ->values()->all();
    }

    public function disconnect(string $provider): void
    {
        $user = Auth::user();
        $account = $user->loginAccounts()->where('provider', $provider)->first();
        if (! $account) {
            return;
        }

        if (! SocialLogin::canDisconnect($user, $provider)) {
            $this->dispatch('ui-toast', variant: 'warning', text: __('This is your only way to log in. Connect another account or set a password first.'));

            return;
        }

        $account->delete();
        Audit::log('user.login-disconnected', $user, ['provider' => $provider], [], SocialLogin::label($provider));
        unset($this->rows);
        $this->dispatch('ui-toast', variant: 'success', text: __(':provider disconnected.', ['provider' => SocialLogin::label($provider)]));
    }
}; ?>

<div>
    @if ($this->rows)
        <div class="mb-6 flex flex-col gap-3">
            <div>
                <x-ui.heading size="md">{{ __('Ways to log in') }}</x-ui.heading>
                <x-ui.text class="mt-1">{{ __('Log in with whatever you have at hand. Always keep at least one way.') }}</x-ui.text>
            </div>

            <div class="divide-y divide-ui-line overflow-hidden rounded-2xl border border-ui-line">
                @foreach ($this->rows as $row)
                    <div wire:key="login-{{ $row['provider'] }}" class="flex items-center gap-3 p-3 sm:gap-4 sm:p-4">
                        <span @class([
                            'grid size-11 shrink-0 place-items-center rounded-xl',
                            'border border-ui-line bg-white' => $row['provider'] === 'google',
                            'bg-[#0f1419] text-white dark:border dark:border-white/15' => $row['provider'] === 'x',
                        ])>
                            <x-social-icon :provider="$row['provider']" @class(['size-[22px]' => $row['provider'] === 'google', 'size-[18px]' => $row['provider'] === 'x']) />
                        </span>
                        <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                            <span class="flex flex-wrap items-center gap-2 font-semibold">
                                {{ $row['label'] }}
                                @if ($row['account'])
                                    <span class="animate-ui-rise rounded-full bg-good-soft px-2 py-0.5 text-xs font-semibold text-good">{{ __('Connected') }}</span>
                                @endif
                            </span>
                            <span class="truncate text-sm text-ui-muted">
                                @if ($row['account'])
                                    {{ $row['provider'] === 'x' && $row['account']->nickname ? '@' . $row['account']->nickname : ($row['account']->email ?: __('Connected')) }}
                                @elseif ($row['provider'] === 'x')
                                    {{ __('Connect it and we tag you on the matchday graphics') }}
                                @else
                                    {{ __('Log in with one tap') }}
                                @endif
                            </span>
                        </div>
                        @if ($row['account'])
                            <x-ui.btn variant="subtle" class="shrink-0" wire:click="disconnect('{{ $row['provider'] }}')"
                                wire:loading.attr="disabled" wire:target="disconnect('{{ $row['provider'] }}')">{{ __('Disconnect') }}</x-ui.btn>
                        @elseif (\App\Support\SocialLogin::enabled($row['provider']))
                            <a href="{{ route('social.redirect', $row['provider']) }}" x-data="{ going: false }" x-on:click="going = true"
                                class="inline-flex shrink-0 items-center justify-center gap-2 h-10 rounded-xl bg-club px-4 text-sm font-semibold text-club-ink transition active:scale-[.97]">
                                <svg x-show="going" x-cloak class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".3" stroke-width="3"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                                {{ __('Connect') }}
                            </a>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</div>
