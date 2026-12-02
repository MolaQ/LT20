<?php

use App\Enums\Permission;
use App\Models\Bot;
use App\Models\Payment;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;

// Nowy wygląd grupy „Ludzie” w panelu (2.12.2026): użytkownicy, boty, płatności, wnioski i biuro z banerem i liczbami.

test('the users banner counts active, online and new accounts', function () {
    User::factory()->create(['last_seen_at' => now()->subMinute()]);
    User::factory()->create(['last_seen_at' => now()->subDays(3), 'created_at' => now()->subDays(30)]);
    User::factory()->create(['last_seen_at' => now()->subDays(20), 'created_at' => now()->subDays(30)]);
    $admin = User::factory()->create(['last_seen_at' => null, 'created_at' => now()->subDays(30)]);

    $page = Livewire::actingAs($admin)->test('pages::dashboard.users');
    expect($page->instance()->stats)->toMatchArray(['users' => 4, 'active' => 2, 'online' => 1, 'new' => 1]);
    $page->assertSee('Active in 7 days')->assertSee('1 online now');
});

test('a bot is renamed right in its row and a bad name is refused', function () {
    PermissionModel::findOrCreate(Permission::SeasonEdit->value, 'web');
    $editor = User::factory()->create();
    $editor->givePermissionTo(Permission::SeasonEdit->value);
    $bot = Bot::create(['name' => 'Robo Lech', 'sort_order' => 1, 'is_active' => true]);
    Bot::create(['name' => 'Robo Warta', 'sort_order' => 2, 'is_active' => false]);

    $page = Livewire::actingAs($editor)->test('pages::dashboard.bots')
        ->call('renameInline', $bot->id, '  Kolejorz   Bot ')->assertReturned(true)
        ->call('renameInline', $bot->id, 'Robo Warta')->assertReturned(false)->assertDispatched('ui-toast');

    expect($bot->fresh()->name)->toBe('Kolejorz Bot');

    $page->set('filter', 'resting');
    expect($page->instance()->bots->pluck('name')->all())->toBe(['Robo Warta']);
});

test('the payments banner sums this month and counts pending payments', function () {
    $fan = User::factory()->create();
    Payment::create(['user_id' => $fan->id, 'kind' => Payment::KIND_SUPPORT, 'amount' => 2500, 'status' => Payment::PAID, 'source' => 'manual', 'premium_days' => 0, 'paid_at' => now()]);
    Payment::create(['user_id' => $fan->id, 'kind' => Payment::KIND_SUPPORT, 'amount' => 1000, 'status' => 'pending', 'source' => 'p24', 'premium_days' => 0]);

    $page = Livewire::actingAs(User::factory()->create())->test('pages::dashboard.payments');
    expect($page->instance()->money)->toMatchArray(['month' => 2500, 'pending' => 1, 'payers' => 1]);
    $page->assertSee('Supporters in 12 months');
});

test('team requests and the office show their banners', function () {
    Livewire::actingAs(User::factory()->create())->test('pages::dashboard.team-requests')->assertSee('Approval rate');
    Livewire::actingAs(User::factory()->create())->test('pages::dashboard.office')->assertSee('Waiting for decision');
});
