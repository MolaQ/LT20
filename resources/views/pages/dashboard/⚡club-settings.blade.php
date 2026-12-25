<?php

use App\Support\Audit;
use App\Support\ClubSettings;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Klub i marka (App\Support\ClubSettings, 10.12.2026, etap 3 projektu „Typer dla każdego klubu”): nazwa klubu i odmiana,
 * przydomek, marka gry, hasło, logo, ikona aplikacji, obrazek do udostępniania i profile społecznościowe. Puste pole = wartość domyślna z config/club.php.
 * Kolory są w panelu „Kolory strony”. Tylko Admin.
 */
new class extends Component {
    use WithFileUploads;

    /** klucz => wartość */
    public array $values = [];

    /** Nowe logo (plik tymczasowy) */
    public $logo = null;

    /** Nowa ikona aplikacji, kwadrat 512×512 (plik tymczasowy) */
    public $icon = null;

    /** Nowy obrazek do udostępniania linków, 1200×630 (plik tymczasowy) */
    public $og_image = null;

    public function mount(): void
    {
        $this->values = array_diff_key(ClubSettings::all(), ClubSettings::images());
    }

    public function render(): View
    {
        return $this->view()->title(__('Club and brand'));
    }

    public function save(): void
    {
        $this->authorizeAdmin();
        $rules = [];
        foreach (ClubSettings::FIELDS as $key => [, $type, $max]) {
            if ($type === 'image') {
                continue;
            }
            $rules['values.'.$key] = array_merge(['nullable', 'string', 'max:'.$max], $type === 'url' ? [$key === 'site_url' ? 'url:http,https' : 'url:https'] : []);
        }
        $labels = collect(ClubSettings::labels())->mapWithKeys(fn ($label, $key) => ['values.'.$key => $label]);
        foreach (array_keys(ClubSettings::images()) as $key) {
            $rules[$key] = ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:'.($key === 'og_image' ? 4096 : 2048)];
            $labels->put($key, ClubSettings::labels()[$key]);
        }
        $this->validate($rules, [], $labels->all());

        $old = ClubSettings::saved();
        ClubSettings::save($this->values);
        foreach (array_keys(ClubSettings::images()) as $key) {
            if ($this->{$key}) {
                ClubSettings::storeImage($key, $this->{$key}->store(ClubSettings::LOGO_DIR, 'public'));
            }
        }
        Audit::log('club_settings.saved', null, $old, ClubSettings::saved(), __('Club and brand'));

        // Pełne przeładowanie: nazwa, logo i marka są w nagłówku i stopce całej strony.
        session()->flash('status', 'club-settings-saved');
        $this->redirect(route('dashboard.club-settings'));
    }

    /** Wartość domyślna jednego pola (zapis dopiero po „Zapisz”). */
    public function restore(string $key): void
    {
        abort_unless(isset(ClubSettings::FIELDS[$key]), 422);
        $this->values[$key] = ClubSettings::defaults()[$key];
    }

    /** Powrót do domyślnego obrazka (logo, icon, og_image). */
    public function restoreImage(string $key): void
    {
        $this->authorizeAdmin();
        $old = ClubSettings::saved();
        ClubSettings::storeImage($key, null);
        Audit::log('club_settings.saved', null, $old, ClubSettings::saved(), __('Club and brand'));
        session()->flash('status', 'club-settings-saved');
        $this->redirect(route('dashboard.club-settings'));
    }

    private function authorizeAdmin(): void
    {
        abort_unless(auth()->user()?->hasRole(\App\Enums\RoleName::Admin->value), 403);
    }
}; ?>

@php
    $labels = \App\Support\ClubSettings::labels();
    $defaults = \App\Support\ClubSettings::defaults();
    $saved = \App\Support\ClubSettings::saved();
    $groups = [
        'club' => [__('Club'), __('Names used in all texts, titles and emails, e.g. “Tip the score of the :club_gen match”. Fill in the genitive forms so the sentences read well.')],
        'brand' => [__('Game brand'), __('Any name you like, e.g. Widzew + Tip or Legia + Bet. The second part is highlighted and can stay empty.')],
        'socials' => [__('Social profiles'), __('Links in the footer and in the data for Google. Leave empty what you do not use.')],
    ];
    $hints = ['social_facebook' => 'https://facebook.com/…', 'social_instagram' => 'https://instagram.com/…', 'social_x' => 'https://x.com/…', 'social_youtube' => 'https://youtube.com/@…', 'social_tiktok' => 'https://tiktok.com/@…', 'social_linkedin' => 'https://linkedin.com/…', 'social_whatsapp' => 'https://whatsapp.com/channel/…', 'site_url' => 'https://typer-klubu.pl'];
@endphp

<div class="flex h-full w-full flex-1 flex-col gap-6">
    <x-admin-hero :title="__('Club and brand')" icon="building-library" :subtitle="__('Club name, game brand, logo, icon, link preview image and social profiles. An empty field means the default value. Colours are in Site colours.')">
        <div class="flex flex-wrap gap-2">
            <button type="button" wire:click="save" wire:loading.attr="disabled" class="inline-flex items-center gap-1.5 rounded-xl bg-(--club-accent) px-3 py-2 text-sm font-bold text-(--club-deep) transition hover:brightness-105"><x-ui.icon name="check" variant="mini" class="size-4" />{{ __('Save') }}</button>
            <a href="{{ route('dashboard.site-colors') }}" wire:navigate class="inline-flex items-center gap-1.5 rounded-xl bg-white/10 px-3 py-2 text-sm font-semibold ring-1 ring-white/15 transition hover:bg-white/20"><x-ui.icon name="paint-brush" variant="mini" class="size-4" />{{ __('Site colours') }}</a>
        </div>
    </x-admin-hero>

    @if (session('status') === 'club-settings-saved')
        <x-ui.callout variant="success" icon="check-circle">{{ __('Settings saved.') }}</x-ui.callout>
    @endif

    <div class="grid gap-6 xl:grid-cols-2">
        @foreach ($groups as $group => [$title, $text])
            <x-ui.card class="space-y-4">
                <div>
                    <x-ui.heading size="lg">{{ $title }}</x-ui.heading>
                    <x-ui.text class="text-sm">{{ $text }}</x-ui.text>
                </div>
                @foreach (\App\Support\ClubSettings::FIELDS as $key => [$fieldGroup, $type])
                    @continue($fieldGroup !== $group || $type === 'image')
                    <div wire:key="field-{{ $key }}" class="space-y-1">
                        <div class="flex items-end gap-2">
                            <x-ui.input class="flex-1" wire:model="values.{{ $key }}" :type="$type === 'url' ? 'url' : 'text'" :label="$labels[$key]" :placeholder="$hints[$key] ?? $defaults[$key]" />
                            @if (isset($saved[$key]))
                                <button type="button" wire:click="restore('{{ $key }}')" class="mb-1 shrink-0 rounded-lg px-2 py-1.5 text-xs font-semibold text-ui-muted hover:bg-ui-raised hover:text-ui-ink" title="{{ __('Restore default') }}">
                                    <x-ui.icon name="arrow-uturn-left" variant="micro" class="size-4" />
                                </button>
                            @endif
                        </div>
                        <x-ui.error :name="'values.'.$key" />
                    </div>
                @endforeach

                @if ($group === 'brand')
                    @php
                        $images = [
                            'logo' => ['1/1', 'png', 512, 'size-20', __('Square, transparent background works best.'), asset(config('club.logo'))],
                            'icon' => ['1/1', 'png', 512, 'size-20', __('Browser tab and phone home screen. Square 512×512, keep the sign away from the edges.'), asset(config('club.icon') ?: 'images/icon-512.png')],
                            'og_image' => ['1200/630', 'jpeg', 1200, 'aspect-[1200/630] w-40', __('Shown when a link is shared on Facebook, X or WhatsApp. 1200×630.'), asset(\App\Support\Seo::defaultImage())],
                        ];
                    @endphp
                    @foreach ($images as $key => [$aspect, $format, $width, $size, $hint, $current])
                        <div wire:key="image-{{ $key }}" class="space-y-2">
                            <x-ui.label>{{ $labels[$key] }}</x-ui.label>
                            <x-ui.text class="text-xs">{{ $hint }}</x-ui.text>
                            <div class="flex items-center gap-4">
                                <img src="{{ $this->{$key} && ! $errors->has($key) ? $this->{$key}->temporaryUrl() : $current }}" alt="{{ $labels[$key] }}" class="{{ $size }} shrink-0 rounded-xl bg-ui-raised object-contain p-1">
                                <div class="min-w-0 flex-1 space-y-2">
                                    <x-ui.image-cropper :model="$key" :aspect="$aspect" :format="$format" :width="$width" :label="__('Choose image')" />
                                    @if (isset($saved[$key]))
                                        <button type="button" wire:click="restoreImage('{{ $key }}')" wire:confirm="{{ __('Restore the default image?') }}" class="text-xs font-semibold text-ui-muted hover:text-ui-ink">{{ __('Restore default') }}</button>
                                    @endif
                                </div>
                            </div>
                            <x-ui.error :name="$key" />
                        </div>
                    @endforeach
                @endif
            </x-ui.card>
        @endforeach
    </div>
</div>
