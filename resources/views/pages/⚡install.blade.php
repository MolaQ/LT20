<?php

use App\Support\ClubSettings;
use App\Support\Installer;
use App\Support\SiteColors;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Kreator pierwszej instalacji (App\Support\Installer, 10.12.2026): 1) klub i odmiana nazw, 2) marka gry i barwy,
 * 3) konto administratora. Dostępny tylko, dopóki nie ma administratora. Później wszystko zmienia się w panelu.
 */
new #[Layout('layouts::auth')] class extends Component {
    public int $step = 1;

    /** Pola klubu i marki (klucze jak App\Support\ClubSettings::FIELDS). */
    public array $club = [];

    /** Barwy: primary, deep, accent. */
    public array $colors = [];

    public string $adminName = '';
    public string $adminEmail = '';
    public string $adminPassword = '';
    public string $adminPassword_confirmation = '';
    public string $teamName = '';

    public function mount(): void
    {
        abort_if(Installer::state() === 'done', 404);
        // Nowy klub wpisuje własne nazwy: wszystkie pola startują puste (bez wartości Lecha z config/club.php).
        $this->club = array_fill_keys(['name', 'name_genitive', 'short_name', 'short_name_genitive', 'nickname', 'nickname_genitive', 'brand_prefix', 'brand_suffix', 'slogan', 'hashtag'], '');
        // Adres strony: ten, pod którym właśnie otwarto kreator (do poprawy), nigdy domyślny z .env.
        $this->club['site_url'] = request()->getSchemeAndHttpHost();
        $all = SiteColors::all();
        $this->colors = ['primary' => $all['primary'], 'deep' => $all['deep'], 'accent' => $all['accent']];
    }

    public function render(): View
    {
        return $this->view()->title(__('Game installation'));
    }

    public function next(): void
    {
        $this->authorizeInstall();
        $this->validateStep($this->step);
        $this->step = min(3, $this->step + 1);
    }

    public function back(): void
    {
        $this->step = max(1, $this->step - 1);
    }

    public function finish(): void
    {
        $this->authorizeInstall();
        foreach ([1, 2, 3] as $step) {
            $this->step = $step;
            $this->validateStep($step);
        }

        $user = Installer::install(
            $this->club,
            $this->colors,
            ['name' => trim($this->adminName), 'email' => trim($this->adminEmail), 'password' => $this->adminPassword, 'team_name' => trim($this->teamName)],
        );
        Auth::login($user);
        session()->regenerate();
        session()->flash('status', 'club-settings-saved');

        $this->redirect(route('dashboard.club-settings'));
    }

    private function validateStep(int $step): void
    {
        $text = fn (int $max, bool $required = true) => [$required ? 'required' : 'nullable', 'string', 'max:'.$max];
        $labels = collect(ClubSettings::labels())->mapWithKeys(fn ($label, $key) => ['club.'.$key => $label])->all();

        match ($step) {
            1 => $this->validate([
                'club.name' => $text(60), 'club.name_genitive' => $text(60), 'club.short_name' => $text(30),
                'club.short_name_genitive' => $text(30), 'club.nickname' => $text(30, false), 'club.nickname_genitive' => $text(30, false),
            ], [], $labels),
            2 => $this->validate([
                'club.brand_prefix' => $text(20), 'club.brand_suffix' => $text(20, false), 'club.site_url' => ['required', 'string', 'max:255', 'url:http,https'], 'club.slogan' => $text(120, false), 'club.hashtag' => $text(30, false),
                'colors.primary' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'], 'colors.deep' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'], 'colors.accent' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            ], [], $labels + ['colors.primary' => __('Club colour'), 'colors.deep' => __('Dark background'), 'colors.accent' => __('Accent')]),
            default => $this->validate([
                'adminName' => ['required', 'string', 'max:255'],
                'adminEmail' => ['required', 'email', 'max:255', 'unique:users,email'],
                'adminPassword' => ['required', 'confirmed', Password::defaults()],
                'teamName' => ['nullable', 'string', 'max:40'],
            ], [], ['adminName' => __('Name'), 'adminEmail' => __('Email address'), 'adminPassword' => __('Password'), 'teamName' => __('Team name')]),
        };
    }

    private function authorizeInstall(): void
    {
        abort_unless(Installer::state() === 'ready', 404);
    }
}; ?>

@php
    $state = \App\Support\Installer::state();
    $labels = \App\Support\ClubSettings::labels();
    $steps = [1 => __('Club'), 2 => __('Brand and colours'), 3 => __('Administrator')];
@endphp

<div class="flex flex-col gap-5">
    <div class="space-y-1 text-center">
        <x-ui.heading size="lg">{{ __('Game installation') }}</x-ui.heading>
        <x-ui.text class="text-sm">{{ __('Set up the game for your club. You can change everything later in the panel.') }}</x-ui.text>
    </div>

    @if ($state === 'migrate')
        <x-ui.callout variant="warning" icon="exclamation-triangle">
            {{ __('The database is not ready. Run the migrations on the server first:') }}
            <code class="mt-1 block text-xs">php artisan migrate --force</code>
        </x-ui.callout>
    @else
        <ol class="grid grid-cols-3 gap-1 text-center text-xs font-semibold">
            @foreach ($steps as $number => $label)
                <li @class(['rounded-lg px-1 py-1.5', 'bg-club text-club-ink' => $step === $number, 'bg-ui-raised text-ui-muted' => $step !== $number])>{{ $number }}. {{ $label }}</li>
            @endforeach
        </ol>

        <form wire:submit="{{ $step < 3 ? 'next' : 'finish' }}" class="flex flex-col gap-4">
            @if ($step === 1)
                @foreach (['name', 'name_genitive', 'short_name', 'short_name_genitive', 'nickname', 'nickname_genitive'] as $key)
                    <x-ui.input wire:model="club.{{ $key }}" :label="$labels[$key]" wire:key="club-{{ $key }}" />
                @endforeach
                <x-ui.text class="text-xs">{{ __('The genitive forms make the sentences read well, e.g. “Tip the score of the :club_gen match”.') }}</x-ui.text>
            @elseif ($step === 2)
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.input wire:model.live.debounce.300ms="club.brand_prefix" :label="$labels['brand_prefix']" />
                    <x-ui.input wire:model.live.debounce.300ms="club.brand_suffix" :label="$labels['brand_suffix']" />
                </div>
                <x-ui.text class="-mt-2 text-xs">{{ __('Any name you like, e.g. Widzew + Tip or Legia + Bet. The second part is highlighted and can stay empty.') }}</x-ui.text>
                <p class="rounded-xl bg-(--club-deep) px-3 py-2 text-center text-lg font-black text-white" style="background: {{ \App\Support\SiteColors::isColor($colors['deep'] ?? null) ? $colors['deep'] : '' }}">
                    {{ $club['brand_prefix'] ?? '' }}<span style="color: {{ \App\Support\SiteColors::isColor($colors['accent'] ?? null) ? $colors['accent'] : '' }}">{{ $club['brand_suffix'] ?? '' }}</span>
                </p>
                <x-ui.input wire:model="club.site_url" type="url" :label="$labels['site_url']" placeholder="https://typer-klubu.pl" />
                <x-ui.text class="-mt-2 text-xs">{{ __('The address of the game with https, used in emails, notifications and shared links.') }}</x-ui.text>
                <x-ui.input wire:model="club.slogan" :label="$labels['slogan']" />
                <x-ui.input wire:model="club.hashtag" :label="$labels['hashtag']" />
                <div class="grid grid-cols-3 gap-3">
                    @foreach (['primary' => __('Club colour'), 'deep' => __('Dark background'), 'accent' => __('Accent')] as $key => $label)
                        <label class="flex flex-col gap-1 text-sm font-semibold" wire:key="color-{{ $key }}">
                            {{ $label }}
                            <input type="color" wire:model.live="colors.{{ $key }}" class="h-10 w-full cursor-pointer rounded-lg border border-ui-line bg-ui-surface">
                            <x-ui.error :name="'colors.'.$key" />
                        </label>
                    @endforeach
                </div>
            @else
                <x-ui.input wire:model="adminName" :label="__('Name')" autocomplete="name" />
                <x-ui.input wire:model="adminEmail" type="email" :label="__('Email address')" autocomplete="email" />
                <x-ui.input wire:model="teamName" :label="__('Team name')" :placeholder="__('Optional, if you also want to play')" />
                <x-ui.input wire:model="adminPassword" type="password" :label="__('Password')" autocomplete="new-password" />
                <x-ui.input wire:model="adminPassword_confirmation" type="password" :label="__('Confirm password')" autocomplete="new-password" />
            @endif

            <div class="flex items-center justify-between gap-2">
                @if ($step > 1)
                    <x-ui.btn variant="ghost" wire:click="back" type="button">{{ __('Back') }}</x-ui.btn>
                @else
                    <span></span>
                @endif
                <x-ui.btn variant="primary" type="submit">{{ $step < 3 ? __('Next step') : __('Finish installation') }}</x-ui.btn>
            </div>
        </form>
    @endif
</div>
