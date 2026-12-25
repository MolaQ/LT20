<?php

use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component {
    use \App\Concerns\SettingsPage;

    public function render(): \Illuminate\Contracts\View\View
    {
        return $this->settingsView('Profile settings');
    }

    use ProfileValidationRules;

    public string $name = '';
    public string $email = '';

    /** Aktywna zakładka: account (domyślna) albo team. Zapamiętana w adresie (?tab=team). */
    #[Url(except: 'account')]
    public string $tab = 'account';

    /**
     * Mount the component.
     */
    /** Zgoda na oznaczanie na X (14.12.2026, App\Support\XAccounts): domyślnie tak, zapis od razu po przełączeniu. */
    public bool $xMentions = true;

    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = (string) Auth::user()->email;
        $this->xMentions = (bool) Auth::user()->x_mentions;
    }

    public function updatedXMentions(): void
    {
        Auth::user()->forceFill(['x_mentions' => $this->xMentions, 'x_notice_seen_at' => Auth::user()->x_notice_seen_at ?? now()])->save();
        $this->dispatch('ui-toast', variant: 'success', text: $this->xMentions ? __('The game may tag you on X.') : __('The game will not tag you on X.'));
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        $rules = $this->profileRules($user->id);
        // Gracz z X bez e-maila (App\Support\SocialLogin) może zapisać profil, nie wpisując adresu.
        if (blank($user->email) && blank($this->email)) {
            $rules['email'] = ['nullable'];
        }

        $validated = $this->validate($rules);
        $validated['email'] = filled($validated['email'] ?? null) ? $validated['email'] : null;

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        $this->dispatch('ui-toast', text: __('Profile updated.'), variant: 'success');
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        // Nowy kod potwierdzający i przejście do strony, na której się go wpisuje.
        $user->sendEmailVerificationNotification();

        $this->redirect(route('verification.notice'), navigate: false);
    }

    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        return Auth::user() instanceof MustVerifyEmail && !Auth::user()->hasVerifiedEmail();
    }

    #[Computed]
    public function showDeleteUser(): bool
    {
        return !Auth::user() instanceof MustVerifyEmail
            || (Auth::user() instanceof MustVerifyEmail && Auth::user()->hasVerifiedEmail());
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :panel="$inPanel" :heading="__('Profile')" :subheading="__('Update your account details and your team')">
        {{-- Zakładki --}}
        <x-ui.segmented wire:model.live="tab" class="mb-5" :options="['account' => __('Account'), 'team' => __('Team')]" />

        @if ($tab === 'team')
            {{-- Zakładka: Drużyna (osobny komponent z własnym formularzem) --}}
            <livewire:pages::settings.team />

            {{-- Herb drużyny (App\Support\Crests): tylko przy włączonym module herbów, zmiana dla premium. --}}
            @if (\App\Support\Crests::enabled())
                <x-ui.separator class="my-6" />
                <livewire:pages::settings.crest-editor />
            @endif
        @else
            {{-- Zakładka: Konto --}}
            <form wire:submit="updateProfileInformation" class="w-full space-y-5">
                <x-ui.input wire:model="name" :label="__('Name')" type="text" required autofocus autocomplete="name" />

                <div>
                    <x-ui.input wire:model="email" :label="__('Email')" type="email" :required="filled(auth()->user()->email)" autocomplete="email" />
                    @if (blank(auth()->user()->email))
                        <x-ui.text class="mt-2 text-sm">{{ __('Add an email to get reminders before the matchday and to recover your account. We will send a code to confirm it.') }}</x-ui.text>
                    @endif

                    @if ($this->hasUnverifiedEmail)
                        <x-ui.text class="mt-3">
                            {{ __('Your email address is unverified.') }}
                            <button type="button" class="font-semibold text-club underline underline-offset-2" wire:click.prevent="resendVerificationNotification">
                                {{ __('Send a code and confirm it.') }}
                            </button>
                        </x-ui.text>

                        @if (session('status') === 'verification-link-sent')
                            <x-ui.text class="mt-2 font-medium text-good">{{ __('A new verification link has been sent to your email address.') }}</x-ui.text>
                        @endif
                    @endif
                </div>

                <x-ui.btn variant="primary" type="submit" data-test="update-profile-button">{{ __('Save') }}</x-ui.btn>
            </form>

            {{-- Oznaczanie na X (14.12.2026): zgoda gracza, login wpisuje i weryfikuje administracja --}}
            <x-ui.separator class="my-6" />
            <div class="space-y-3" id="x">
                <x-ui.heading>{{ __('Tagging on X') }}</x-ui.heading>
                <x-ui.switch wire:model.live="xMentions" :label="__('The game may tag me on X')"
                    :description="__('When our X account posts a graphic with your team (results, tables, top games), it can add your @login. Only if the administration has verified your X account.')" />
                <x-ui.text size="sm">
                    @if (Auth::user()->x_handle)
                        {{ __('Verified X account: @:handle', ['handle' => Auth::user()->x_handle]) }}
                    @else
                        {{ __('No X account is verified for you. Want to be tagged? Send us your X login in a message.') }}
                    @endif
                </x-ui.text>
            </div>

            @if ($this->showDeleteUser)
                <livewire:pages::settings.delete-user-form />
            @endif
        @endif
    </x-pages::settings.layout>
</section>
