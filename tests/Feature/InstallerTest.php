<?php

use App\Enums\RoleName;
use App\Models\LechPlayer;
use App\Models\User;
use App\Support\ClubSettings;
use App\Support\ClubText;
use App\Support\Installer;
use App\Support\SiteColors;
use Database\Seeders\DatabaseSeeder;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// Kreator pierwszej instalacji (etap 5, 10.12.2026).

beforeEach(function () {
    ClubSettings::flush();
    SiteColors::flush();
});

test('a fresh install sets up the club, the colours and the administrator', function () {
    expect(Installer::state())->toBe('ready');
    $this->get(route('install'))->assertOk()->assertSee(__('Game installation'));

    Livewire::test('pages::install')
        ->set('club.name', 'Orły Przykładowo')
        ->set('club.name_genitive', 'Orłów Przykładowo')
        ->set('club.short_name', 'Orły')
        ->set('club.short_name_genitive', 'Orłów')
        ->call('next')
        ->assertHasNoErrors()
        ->assertSet('step', 2)
        ->set('club.brand_prefix', '#Orły')
        ->set('club.site_url', 'https://orlytyper.pl')
        ->set('colors.primary', '#aa0000')
        ->call('next')
        ->assertSet('step', 3)
        ->set('adminName', 'Admin Orłów')
        ->set('adminEmail', 'admin@example.com')
        ->set('adminPassword', 'Bardzo-Tajne-Haslo-2026')
        ->set('adminPassword_confirmation', 'Bardzo-Tajne-Haslo-2026')
        ->call('finish')
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard.club-settings'));

    $admin = User::where('email', 'admin@example.com')->sole();
    expect($admin->hasRole(RoleName::Admin->value))->toBeTrue()
        ->and($admin->email_verified_at)->not->toBeNull()
        ->and(ClubSettings::saved())->toMatchArray(['name' => 'Orły Przykładowo', 'short_name_genitive' => 'Orłów', 'brand_prefix' => '#Orły', 'site_url' => 'https://orlytyper.pl'])
        ->and(SiteColors::saved()['primary'] ?? null)->toBe('#aa0000')
        ->and(Installer::state())->toBe('done');

    $this->get(route('install'))->assertNotFound();
});

test('the installer starts empty and refuses a missing club name', function () {
    Livewire::test('pages::install')->assertSet('club.name', '')->call('next')->assertHasErrors(['club.name'])->assertSet('step', 1);
});

test('the site address from the settings replaces APP_URL', function () {
    ClubSettings::save(['site_url' => 'https://orlytyper.pl/']);
    ClubSettings::apply();

    expect(config('app.url'))->toBe('https://orlytyper.pl')
        ->and(ClubText::domain())->toBe('orlytyper.pl');
});

test('the installer is closed once an administrator exists', function () {
    Role::findOrCreate(RoleName::Admin->value, 'web');
    User::factory()->create()->assignRole(RoleName::Admin->value);

    $this->get(route('install'))->assertNotFound();
});

test('a new club install seeds no administrator and no squad', function () {
    config(['club.new_install' => true]);

    $this->seed(DatabaseSeeder::class);

    expect(Installer::state())->toBe('ready')
        ->and(LechPlayer::count())->toBe(0)
        ->and(User::where('email', 'marcin.molak@gmail.com')->exists())->toBeFalse();
});
