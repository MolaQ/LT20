<?php

use App\Notifications\PushMessage;
use App\Support\EveMail;
use App\Support\MatchdayCalendar;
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

    /** Kalendarz kolejek (App\Support\MatchdayCalendar): przypomnienie w minutach przed gwizdkiem (0 = bez). */
    public int $calendarAlarm = MatchdayCalendar::DEFAULT_ALARM;

    /** ✅ w tytule kolejki z typem gracza. */
    public bool $calendarDone = true;

    /** Rozgrywki gracza w kolejce (także sparingi i puchary) w opisie wydarzenia. */
    public bool $calendarExtra = false;

    public function mount(): void
    {
        $calendar = MatchdayCalendar::prefs(auth()->user());
        $this->calendarAlarm = $calendar['alarm'];
        $this->calendarDone = $calendar['done'];
        $this->calendarExtra = $calendar['extra'];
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

    public function updatedCalendarAlarm(): void
    {
        $alarm = in_array($this->calendarAlarm, MatchdayCalendar::ALARMS, true) ? $this->calendarAlarm : MatchdayCalendar::DEFAULT_ALARM;
        MatchdayCalendar::savePrefs(auth()->user(), ['alarm' => $alarm]);
        $this->calendarAlarm = $alarm;
        $this->dispatch('ui-toast', text: __('Saved. The calendar picks up the change at its next refresh.'));
    }

    public function updatedCalendarDone(): void
    {
        MatchdayCalendar::savePrefs(auth()->user(), ['done' => $this->calendarDone]);
        $this->dispatch('ui-toast', text: __('Saved. The calendar picks up the change at its next refresh.'));
    }

    public function updatedCalendarExtra(): void
    {
        MatchdayCalendar::savePrefs(auth()->user(), ['extra' => $this->calendarExtra]);
        $this->dispatch('ui-toast', text: __('Saved. The calendar picks up the change at its next refresh.'));
    }

    /** Adresy do dodania kalendarza (token powstaje przy pierwszym otwarciu ustawień). */
    #[Computed]
    public function calendarLinks(): array
    {
        abort_unless(MatchdayCalendar::on(), 404);

        return MatchdayCalendar::links(auth()->user());
    }

    /** Nowy link: stary przestaje działać we wszystkich kalendarzach. */
    public function resetCalendar(): void
    {
        abort_unless(MatchdayCalendar::on(), 404);
        MatchdayCalendar::resetToken(auth()->user());
        unset($this->calendarLinks);
        $this->dispatch('ui-toast', variant: 'success', text: __('New calendar link created. The old one no longer works: add the calendar again.'));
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
        {{-- Kolejki w kalendarzu telefonu (25.12.2026, App\Support\MatchdayCalendar): osobisty link do subskrypcji --}}
        @if (\App\Support\MatchdayCalendar::on())
        @php
            $calendar = $this->calendarLinks;
            $alarms = collect(\App\Support\MatchdayCalendar::ALARMS)->mapWithKeys(fn (int $m) => [$m => match (true) {
                $m === 0 => __('No reminder'),
                $m >= 1440 => __('Day before'),
                $m >= 60 => trans_choice(':count hour before|:count hours before', intdiv($m, 60)),
                default => __(':count min before', ['count' => $m]),
            }])->all();
        @endphp
        <div class="mt-6 space-y-4 border-t border-ui-line pt-5" id="kalendarz">
            <div class="flex items-start gap-3">
                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-lech-50 text-club dark:bg-lech-950/60">
                    <x-ui.icon name="calendar-days" class="size-5" />
                </span>
                <div class="min-w-0">
                    <div class="font-display text-lg font-bold leading-tight">{{ __('Matchdays in your calendar') }}</div>
                    <p class="text-sm text-ui-muted">{{ __('Every match of the season starts at the first whistle, when tipping closes. A rescheduled match moves by itself in your phone.') }}</p>
                </div>
            </div>
            <x-ui.filter-pills model="calendarAlarm" :value="$calendarAlarm" :options="$alarms" :label="__('Reminder')" />
            <x-ui.switch wire:model.live="calendarDone" :label="__('Mark tipped matchdays')" :description="__('A tipped matchday gets ✅ in its title and loses the reminder.')" />
            <x-ui.switch wire:model.live="calendarExtra" :label="__('Also friendlies and cups')" :description="__('The event lists your competitions in this matchday, friendlies too, with the number of footballers in each squad.')" />
            <div class="flex flex-wrap items-center gap-2">
                <x-ui.btn variant="primary" icon="plus" x-on:click="$dispatch('ui-sheet', { name: 'calendar-add' })">{{ __('Add to calendar') }}</x-ui.btn>
                <x-ui.btn size="sm" variant="ghost" icon="arrow-path" wire:click="resetCalendar" wire:confirm="{{ __('Create a new link? The old one stops working in every calendar where you added it.') }}">{{ __('New link') }}</x-ui.btn>
            </div>
            <p class="text-xs text-ui-muted">{{ __('Google Calendar refreshes subscriptions less often (up to a day) and ignores reminders from the link: set a default notification for this calendar in Google.') }}</p>
        </div>

        <x-ui.sheet name="calendar-add" :title="__('Where to add?')">
            @php
                $options = [
                    ['href' => $calendar['webcal'], 'logo' => 'iOS', 'bg' => 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900', 'title' => __('iPhone, iPad or Mac'), 'hint' => __('The Subscribe window opens')],
                    ['href' => $calendar['google'], 'logo' => 'G', 'bg' => 'bg-[#1a73e8] text-white', 'title' => __('Google Calendar'), 'hint' => __('Android and browser')],
                    ['href' => $calendar['outlook'], 'logo' => 'O', 'bg' => 'bg-[#0f6cbd] text-white', 'title' => 'Outlook', 'hint' => __('Microsoft account')],
                ];
            @endphp
            <ul class="space-y-2">
                @foreach ($options as $i => $option)
                    <li class="animate-[ui-rise_.35s_ease-out_both]" style="animation-delay: {{ $i * 50 }}ms">
                        <a href="{{ $option['href'] }}" target="_blank" rel="noopener" x-on:click="$dispatch('ui-sheet', { name: 'calendar-add', open: false })"
                            class="flex items-center gap-3 rounded-2xl border border-ui-line bg-ui-surface p-3 transition hover:border-club active:scale-[.98]">
                            <span class="{{ $option['bg'] }} grid size-10 shrink-0 place-items-center rounded-xl text-sm font-bold">{{ $option['logo'] }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="block font-semibold">{{ $option['title'] }}</span>
                                <span class="block text-sm text-ui-muted">{{ $option['hint'] }}</span>
                            </span>
                            <x-ui.icon name="chevron-right" variant="mini" class="text-ui-muted rtl:rotate-180" />
                        </a>
                    </li>
                @endforeach
                <li class="animate-[ui-rise_.35s_ease-out_both]" style="animation-delay: 150ms">
                    <button type="button" x-data
                        x-on:click="navigator.clipboard?.writeText(@js($calendar['https'])).then(() => $dispatch('ui-toast', { text: @js(__('Link copied. Paste it in your calendar app as a subscription (from URL).')), variant: 'success' })).catch(() => {}); $dispatch('ui-sheet', { name: 'calendar-add', open: false })"
                        class="flex w-full items-center gap-3 rounded-2xl border border-ui-line bg-ui-surface p-3 text-start transition hover:border-club active:scale-[.98]">
                        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-ui-raised text-ui-muted"><x-ui.icon name="link" class="size-5" /></span>
                        <span class="min-w-0 flex-1">
                            <span class="block font-semibold">{{ __('Copy link') }}</span>
                            <span class="block text-sm text-ui-muted">{{ __('For another calendar app') }}</span>
                        </span>
                    </button>
                </li>
            </ul>
            <p class="text-xs text-ui-muted">{{ __('The link is personal: do not share it. If it leaks, create a new one.') }}</p>
        </x-ui.sheet>
        @endif

        {{-- Kanał WhatsApp gry (25.12.2026): tylko gdy admin wpisał adres w panelu „Klub i marka” --}}
        @if ($whatsapp = \App\Support\WhatsAppQueue::channelUrl())
            <div class="mt-6 flex items-center gap-3 border-t border-ui-line pt-5">
                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-[#25d366]/15 text-[#128c4a]">@include('partials.whatsapp-icon', ['class' => 'size-5'])</span>
                <div class="min-w-0 flex-1">
                    <div class="font-semibold">{{ __('WhatsApp channel') }}</div>
                    <p class="text-sm text-ui-muted">{{ __('A reminder before tipping closes and the graphic after the matchday.') }}</p>
                </div>
                <a href="{{ $whatsapp }}" target="_blank" rel="noopener" class="shrink-0 whitespace-nowrap font-semibold text-club hover:underline">{{ __('Follow') }} ›</a>
            </div>
        @endif
    </x-pages::settings.layout>
</section>
