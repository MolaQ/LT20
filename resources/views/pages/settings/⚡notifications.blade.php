<?php

use App\Notifications\PushMessage;
use App\Support\EveMail;
use App\Support\Push;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Powiadomienia push na telefon: włączenie w tej przeglądarce (subskrypcja z service workera) i wybór rodzajów
 * (users.push_prefs). Wysyłka: App\Support\Push.
 */
new class extends Component {
    use \App\Concerns\SettingsPage;

    public function render(): \Illuminate\Contracts\View\View
    {
        return $this->settingsView('Notification settings');
    }

    /** @var array<string, bool> */
    public array $prefs = [];

    /** Mail przed kolejką: ile godzin przed meczem (0 = wyłączony, App\Support\EveMail). */
    public int $emailHours = EveMail::DEFAULT_HOURS;

    /** Mail z podsumowaniem po kolejce (App\Support\RecapMail). */
    public bool $emailRecap = true;

    /** Jak dostać podsumowanie kolejki: email, push, both albo none (mail = users.email_recap, push = rodzaj „results”). */
    public string $recapChannel = 'email';

    public function mount(): void
    {
        foreach (Push::KINDS as $kind) {
            $this->prefs[$kind] = auth()->user()->wantsPush($kind);
        }
        $this->emailHours = (int) auth()->user()->email_reminder_hours;
        $this->emailRecap = (bool) auth()->user()->email_recap;
        $this->recapChannel = self::channel($this->emailRecap, $this->prefs['results'] ?? true);
    }

    private static function channel(bool $email, bool $push): string
    {
        return $email ? ($push ? 'both' : 'email') : ($push ? 'push' : 'none');
    }

    public function updatedRecapChannel(): void
    {
        $channel = in_array($this->recapChannel, ['email', 'push', 'both', 'none'], true) ? $this->recapChannel : 'email';
        $this->emailRecap = in_array($channel, ['email', 'both'], true);
        $this->prefs['results'] = in_array($channel, ['push', 'both'], true);
        $user = auth()->user();
        $user->forceFill(['email_recap' => $this->emailRecap, 'push_prefs' => array_merge((array) $user->push_prefs, ['results' => $this->prefs['results']])])->save();
        $this->recapChannel = $channel;
        $this->dispatch('ui-toast', text: __('Saved.'));
    }

    public function updatedEmailRecap(): void
    {
        auth()->user()->forceFill(['email_recap' => $this->emailRecap])->save();
        $this->recapChannel = self::channel($this->emailRecap, $this->prefs['results'] ?? true);
        $this->dispatch('ui-toast', text: __('Saved.'));
    }

    public function updatedEmailHours(): void
    {
        $hours = in_array($this->emailHours, EveMail::HOURS, true) ? $this->emailHours : 0;
        auth()->user()->forceFill(['email_reminder_hours' => $hours])->save();
        $this->emailHours = $hours;
        $this->dispatch('ui-toast', text: __('Saved.'));
    }

    public function updatedPrefs(): void
    {
        $prefs = [];
        foreach (Push::KINDS as $kind) {
            $prefs[$kind] = (bool) ($this->prefs[$kind] ?? $kind !== 'live');
        }

        auth()->user()->forceFill(['push_prefs' => $prefs])->save();
        $this->dispatch('ui-toast', text: __('Saved.'));
    }

    /** Subskrypcja z przeglądarki (PushSubscription.toJSON): endpoint i klucze. */
    public function save(array $subscription): void
    {
        $endpoint = (string) ($subscription['endpoint'] ?? '');
        abort_unless(str_starts_with($endpoint, 'https://') && strlen($endpoint) <= 500, 422);

        auth()->user()->updatePushSubscription(
            $endpoint,
            $subscription['keys']['p256dh'] ?? null,
            $subscription['keys']['auth'] ?? null,
            'aes128gcm',
        );

        $this->dispatch('ui-toast', text: __('Notifications are on in this browser.'), variant: 'success');
    }

    public function remove(string $endpoint): void
    {
        auth()->user()->deletePushSubscription($endpoint);
        $this->dispatch('ui-toast', text: __('Notifications are off in this browser.'));
    }

    /** Próbne powiadomienie na wszystkie przeglądarki gracza. */
    public function test(): void
    {
        auth()->user()->notify(new PushMessage(\App\Support\ClubText::game(), 'Test notification. It works!', route('home'), 'test'));
        $this->dispatch('ui-toast', text: __('Test notification sent.'));
    }

    /** Rodzaje powiadomień: [nazwa, opis]. */
    #[Computed]
    public function labels(): array
    {
        return array_diff_key([
            'open' => [__('Tipping is open'), __('A new matchday is ready to tip (up to a week before the match).')],
            'eve' => [__('Day before the match'), __('About :hours hours before kick-off, only if you have not tipped yet.', ['hours' => Push::EVE_HOURS])],
            'reminder' => [__('Last call'), __(':minutes minutes before kick-off, only if you have not tipped yet.', ['minutes' => Push::REMINDER_MINUTES])],
            'lineup' => [__('Squad and questions'), __('With the last call, if you have tipped but left a squad empty or questions unanswered. Also when a player of your squad will not recover in time and drops out of it.')],
            'results' => [__('Results and points'), __('The score and your points after the matchday is settled.')],
            'schedule' => [__('Match schedule changes'), __('A match gets a new date, time or matchday number (e.g. a friendly added before it).')],
            'rival' => [__('Your rival has tipped'), __('Your league rival has tipped and you have not yet.')],
            'live' => [__('Live: my duels'), __('Goals and lost bonuses in your duels while Lech is playing. Off until you switch it on.')],
            'friendly' => [__('Friendlies'), __('Someone challenges you to a friendly or accepts your challenge.')],
            'message' => [__('Messages'), auth()->user()?->hasRole(\App\Enums\RoleName::Admin->value)
                ? __('A player writes to you or the administrator replies to your message.')
                : __('The administrator replies to your message.')],
        ], (\App\Support\Friendlies::on() ? [] : ['friendly' => true])
            // Przy włączonym mailu z podsumowaniem wynik po kolejce wybiera się niżej, razem z mailem.
            + (\App\Support\Modules::enabled(\App\Support\Modules::RECAP_MAIL) ? ['results' => true] : []));
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :panel="$inPanel" :heading="__('Notifications')" :subheading="__('Push notifications on your phone or computer.')">
        @if (! \App\Support\Push::enabled())
            <x-ui.callout icon="information-circle">{{ __('Notifications are not configured on this server yet.') }}</x-ui.callout>
        @else
            <div x-data="uiPush(@js((string) config('webpush.vapid.public_key')))" class="space-y-5">
                <template x-if="!supported">
                    <x-ui.callout icon="information-circle">
                        {{ __('This browser does not support notifications. On iPhone add the site to the home screen first (Share, Add to Home Screen) and open it from there.') }}
                    </x-ui.callout>
                </template>

                <template x-if="supported && permission === 'denied'">
                    <x-ui.callout variant="warning" icon="exclamation-triangle">
                        {{ __('Notifications are blocked for this site. Allow them in the browser settings and reload the page.') }}
                    </x-ui.callout>
                </template>

                <div x-show="supported && permission !== 'denied'" class="flex flex-wrap items-center gap-2">
                    <x-ui.btn variant="primary" icon="bell" x-show="!subscribed" x-on:click="enable()" x-bind:disabled="busy">{{ __('Turn on notifications') }}</x-ui.btn>
                    <x-ui.chip variant="good" x-show="subscribed" x-cloak>{{ __('On in this browser') }}</x-ui.chip>
                    <x-ui.btn size="sm" variant="ghost" x-show="subscribed" x-cloak x-on:click="test()">{{ __('Send a test') }}</x-ui.btn>
                    <x-ui.btn size="sm" variant="subtle" x-show="subscribed" x-cloak x-on:click="disable()" x-bind:disabled="busy">{{ __('Turn off') }}</x-ui.btn>
                </div>

                <div class="space-y-4 border-t border-ui-line pt-5">
                    @foreach ($this->labels as $kind => [$label, $description])
                        <x-ui.switch wire:model.live="prefs.{{ $kind }}" :label="$label" :description="$description" wire:key="push-{{ $kind }}" />
                    @endforeach
                </div>
            </div>
        @endif

        {{-- Mail przed kolejką, gdy push nie dociera (App\Support\EveMail) --}}
        <div class="mt-6 space-y-2 border-t border-ui-line pt-5">
            <x-ui.select wire:model.live="emailHours" :label="__('Email reminder')">
                @foreach (\App\Support\EveMail::HOURS as $hours)
                    <x-ui.select.option value="{{ $hours }}">{{ trans_choice(':count hour before the match|:count hours before the match', $hours) }}</x-ui.select.option>
                @endforeach
                <x-ui.select.option value="0">{{ __('Do not send') }}</x-ui.select.option>
            </x-ui.select>
            <p class="text-sm text-ui-muted">{{ __('An email to :email if you have not tipped the matchday yet. When push notifications reach you before the match, we do not send it.', ['email' => auth()->user()->email]) }}</p>
            <div class="pt-3"></div>
            @if (\App\Support\Modules::enabled(\App\Support\Modules::RECAP_MAIL))
                {{-- Podsumowanie kolejki: gracz wybiera, jak je dostać --}}
                @php
                    $push = \App\Support\Push::enabled();
                    $channels = ['email' => __('Email'), 'push' => __('Push'), 'both' => __('Email and push'), 'none' => __('Do not send')];
                    if (! $push) {
                        unset($channels['push'], $channels['both']);
                    }
                @endphp
                <x-ui.filter-pills model="recapChannel" :value="$recapChannel === 'both' && ! $push ? 'email' : $recapChannel" :options="$channels" :label="__('Matchday summary')" />
                <p class="text-sm text-ui-muted">{{ __('After the matchday: the score, your points, your results in every competition, who scored from your squad and the next matchday. The email comes the morning after the match, the push right after the results.') }}</p>
            @endif
        </div>
    </x-pages::settings.layout>
</section>
