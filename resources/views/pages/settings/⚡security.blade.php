<?php

use App\Concerns\PasswordValidationRules;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Livewire\Component;

new class extends Component {
    use \App\Concerns\SettingsPage;

    public function render(): \Illuminate\Contracts\View\View
    {
        return $this->settingsView('Security settings');
    }

    use PasswordValidationRules;

    public string $current_password = '';
    public string $password = '';
    public string $password_confirmation = '';



    /**
     * Mount the component.
     */
    public function mount(DisableTwoFactorAuthentication $disableTwoFactorAuthentication): void
    {

    }

    /**
     * Update the password for the currently authenticated user.
     */
    public function updatePassword(): void
    {
        // Konto założone przez Google lub X nie ma hasła (App\Support\SocialLogin): ustawia je bez obecnego hasła.
        $hasPassword = filled(Auth::user()->password);

        try {
            $validated = $this->validate(array_filter([
                'current_password' => $hasPassword ? $this->currentPasswordRules() : null,
                'password' => $this->passwordRules(),
            ]));
        } catch (ValidationException $e) {
            $this->reset('current_password', 'password', 'password_confirmation');

            throw $e;
        }

        Auth::user()->update([
            'password' => $validated['password'],
        ]);

        $this->reset('current_password', 'password', 'password_confirmation');

        $this->dispatch('ui-toast', text: $hasPassword ? __('Password updated.') : __('Password set. You can also log in with your email now.'), variant: 'success');
    }


}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    @php $hasPassword = filled(auth()->user()->password); @endphp

    <x-pages::settings.layout :panel="$inPanel" :heading="__('Security')" :subheading="__('How you log in to your account')">
        {{-- Google i X (App\Support\SocialLogin, 25.12.2026) --}}
        <livewire:pages::settings.login-methods />

        <x-ui.heading size="md">{{ $hasPassword ? __('Update password') : __('Set a password') }}</x-ui.heading>
        <x-ui.text class="mb-4 mt-1">
            {{ $hasPassword
                ? __('Ensure your account is using a long, random password to stay secure')
                : (auth()->user()->email
                    ? __('Your account was created with Google or X. Set a password to also log in with your email.')
                    : __('Your account was created with X and has no email. Add an email in your profile, then set a password, so you do not depend on X alone.')) }}
        </x-ui.text>

        <form method="POST" wire:submit="updatePassword" class="space-y-5">
            @if ($hasPassword)
                <x-ui.input wire:model="current_password" :label="__('Current password')" type="password" required autocomplete="current-password" viewable />
            @endif
            <x-ui.input wire:model="password" :label="__('New password')" type="password" required autocomplete="new-password"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}" viewable />
            <x-ui.input wire:model="password_confirmation" :label="__('Confirm password')" type="password" required autocomplete="new-password"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}" viewable />

            <x-ui.btn variant="primary" type="submit" data-test="update-password-button">{{ __('Save') }}</x-ui.btn>
        </form>
    </x-pages::settings.layout>
</section>
