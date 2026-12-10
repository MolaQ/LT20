<?php

use App\Enums\Permission;
use App\Enums\RoleName;
use App\Models\User;
use App\Support\ClubSettings;
use App\Support\Seo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role;

// Klub i marka (App\Support\ClubSettings, 10.12.2026): ustawienia z panelu nadpisują config('club.*'), puste = domyślne.

beforeEach(function () {
    ClubSettings::flush();
});

function clubAdmin(): User
{
    PermissionModel::findOrCreate(Permission::DashboardAccess->value, 'web');
    Role::findOrCreate(RoleName::Admin->value, 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo(Permission::DashboardAccess->value);
    $admin->assignRole(RoleName::Admin->value);

    return $admin;
}

test('an admin changes the club name and brand and the site uses them', function () {
    $admin = clubAdmin();

    Livewire::actingAs($admin)->test('pages::dashboard.club-settings')
        ->set('values.name', 'Orły Przykładowo')
        ->set('values.brand_prefix', '#Orły')
        ->set('values.social_facebook', 'https://facebook.com/orlytyper')
        ->call('save')
        ->assertHasNoErrors();

    expect(ClubSettings::saved())->toMatchArray(['name' => 'Orły Przykładowo', 'brand_prefix' => '#Orły', 'social_facebook' => 'https://facebook.com/orlytyper'])
        ->and(ClubSettings::saved())->not->toHaveKey('short_name');

    ClubSettings::apply();
    expect(config('club.name'))->toBe('Orły Przykładowo')
        ->and(config('app.name'))->toBe('#Orły'.config('club.brand.suffix'))
        ->and(Seo::socials())->toHaveKey('facebook');
});

test('an empty field goes back to the default and a wrong link is refused', function () {
    $admin = clubAdmin();
    $default = ClubSettings::defaults()['name'];

    Livewire::actingAs($admin)->test('pages::dashboard.club-settings')
        ->set('values.name', '')
        ->set('values.social_x', 'nie-link')
        ->call('save')
        ->assertHasErrors(['values.social_x']);

    Livewire::actingAs($admin)->test('pages::dashboard.club-settings')
        ->set('values.name', '')
        ->call('save')
        ->assertHasNoErrors();

    expect(ClubSettings::saved())->not->toHaveKey('name')
        ->and(ClubSettings::all()['name'])->toBe($default);
});

test('an admin uploads the game logo and can restore the default', function () {
    Storage::fake('public');
    $admin = clubAdmin();

    Livewire::actingAs($admin)->test('pages::dashboard.club-settings')
        ->set('logo', UploadedFile::fake()->image('logo.png', 256, 256))
        ->call('save')
        ->assertHasNoErrors();

    $path = ClubSettings::saved()['logo'];
    Storage::disk('public')->assertExists($path);

    Livewire::actingAs($admin)->test('pages::dashboard.club-settings')->call('restoreImage', 'logo');
    expect(ClubSettings::saved())->not->toHaveKey('logo');
    Storage::disk('public')->assertMissing($path);
});

test('only an admin opens the club settings', function () {
    // Bez uprawnień do panelu: przekierowanie (strefa panelu), nigdy strona ustawień.
    expect($this->actingAs(User::factory()->create())->get(route('dashboard.club-settings'))->status())->toBeIn([302, 403]);
    $this->actingAs(clubAdmin())->get(route('dashboard.club-settings'))->assertOk()->assertSee(__('Club and brand'));
});

test('an uploaded app icon and link preview image replace the defaults on the site', function () {
    Storage::fake('public');
    $admin = clubAdmin();

    Livewire::actingAs($admin)->test('pages::dashboard.club-settings')
        ->set('icon', UploadedFile::fake()->image('icon.png', 512, 512))
        ->set('og_image', UploadedFile::fake()->image('share.jpg', 1200, 630))
        ->call('save')
        ->assertHasNoErrors();

    $saved = ClubSettings::saved();
    Storage::disk('public')->assertExists($saved['icon']);
    Storage::disk('public')->assertExists($saved['og_image']);

    ClubSettings::apply();
    expect(Seo::defaultImage())->toBe('storage/'.$saved['og_image']);
    $this->get(route('manifest'))->assertJsonPath('icons.0.src', '/storage/'.$saved['icon']);
    $this->get(route('home'))
        ->assertSee(asset('storage/'.$saved['icon']), false)
        ->assertSee(asset('storage/'.$saved['og_image']), false);

    // Zapis samych pól tekstowych nie kasuje obrazków.
    Livewire::actingAs($admin)->test('pages::dashboard.club-settings')->set('values.slogan', 'Nowe hasło')->call('save');
    expect(ClubSettings::saved())->toHaveKeys(['icon', 'og_image']);
});
