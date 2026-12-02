<?php

use App\Enums\Permission;
use App\Models\User;
use Spatie\Permission\Models\Permission as PermissionModel;

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('users without dashboard access are sent to the home page', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    // Brak uprawnienia dashboard-access: obsługa UnauthorizedException w bootstrap/app.php przekierowuje na stronę główną.
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('home'));
});

test('users with dashboard access can visit the dashboard', function () {
    PermissionModel::findOrCreate(Permission::DashboardAccess->value, 'web');

    $user = User::factory()->create();
    $user->givePermissionTo(Permission::DashboardAccess->value);
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();
});

test('the panel menu has the new groups and the search box', function () {
    PermissionModel::findOrCreate(Permission::DashboardAccess->value, 'web');
    PermissionModel::findOrCreate(Permission::SeasonList->value, 'web');
    PermissionModel::findOrCreate(Permission::NewsCreate->value, 'web');

    $user = User::factory()->create();
    $user->givePermissionTo([Permission::DashboardAccess->value, Permission::SeasonList->value, Permission::NewsCreate->value]);

    $this->actingAs($user)->get(route('dashboard'))->assertOk()
        ->assertSee(__('Search the panel'))
        ->assertSee(__('Match day'))
        ->assertSee(__('Content and marketing'))
        ->assertSee(__('Result and match report'));
});
