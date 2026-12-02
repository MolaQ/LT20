<?php

use App\Models\AuditLog;
use App\Models\User;
use Livewire\Livewire;

// Nowy wygląd ustawień i systemu w panelu (2.12.2026): baner z liczbami zamiast samego tytułu.

test('the change log banner counts today and names the most active person of the week', function () {
    $admin = User::factory()->create(['name' => 'Marta Admin']);
    AuditLog::create(['actor_id' => $admin->id, 'event' => 'news.created', 'description' => 'Test']);
    AuditLog::create(['actor_id' => $admin->id, 'event' => 'news.updated', 'description' => 'Test']);

    Livewire::actingAs($admin)->test('pages::dashboard.logs')
        ->assertSee('Most active this week')
        ->assertSee('Marta Admin');
});

test('settings pages show their banners', function () {
    $admin = User::factory()->create();

    Livewire::actingAs($admin)->test('pages::dashboard.modules')->assertSee('Turned on');
    Livewire::actingAs($admin)->test('pages::dashboard.roles')->assertSee('Users with a role');
    Livewire::actingAs($admin)->test('pages::dashboard.checklist')->assertSee('Left to do');
});
