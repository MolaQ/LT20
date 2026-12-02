<?php

use App\Enums\RoleName;
use App\Models\Conversation;
use App\Models\User;
use App\Notifications\PushMessage;
use App\Support\Messages;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// Wiadomości gracz ↔ administrator (02.12.2026) zamiast Biura skarg i wniosków.

test('a player writes to the administrator and sees the reply as unread', function () {
    $player = User::factory()->create();
    $admin = User::factory()->create();

    Livewire::actingAs($player)->test('pages::messages')
        ->set('subject', 'Zgubiony typ XYZ')
        ->set('body', 'Typ na kolejkę się nie zapisał.')
        ->call('start')
        ->assertHasNoErrors();

    $conversation = Conversation::where('user_id', $player->id)->firstOrFail();
    expect($conversation->subject)->toBe('Zgubiony typ XYZ')
        ->and($conversation->messages()->count())->toBe(1)
        ->and(Messages::unreadForAdmin())->toBe(1);

    Livewire::actingAs($admin)->test('pages::dashboard.messages')
        ->call('open', $conversation->id)
        ->assertSee('Typ na kolejkę się nie zapisał.')
        ->set('reply', 'Już poprawione.')
        ->call('send');

    expect(Messages::unreadForAdmin())->toBe(0)
        ->and(Messages::unreadFor($player))->toBe(1);

    Livewire::actingAs($player)->test('pages::messages', ['thread' => $conversation->id])
        ->assertSee('Już poprawione.');

    expect(Messages::unreadFor($player))->toBe(0);
});

test('a player cannot read or write in someone else\'s conversation', function () {
    $owner = User::factory()->create();
    $conversation = Messages::start($owner, Conversation::OTHER, 'Prywatna sprawa QWE', 'Treść tylko dla admina.');

    Livewire::actingAs(User::factory()->create())->test('pages::messages', ['thread' => $conversation->id])
        ->assertDontSee('Treść tylko dla admina.')
        ->assertSet('thread', null);
});

test('only a banned player can appeal and the administrator lifts the ban from the conversation', function () {
    Role::findOrCreate(RoleName::Banned->value, 'web');
    Role::findOrCreate(RoleName::User->value, 'web');
    $player = User::factory()->create();

    expect(Messages::topics($player))->not->toHaveKey(Conversation::BAN_APPEAL);

    $player->assignRole(RoleName::Banned->value);
    $conversation = Messages::start($player->fresh(), Conversation::BAN_APPEAL, '', 'Proszę o zdjęcie bana.');

    Livewire::actingAs(User::factory()->create())->test('pages::dashboard.messages')
        ->call('open', $conversation->id)
        ->assertSee('Lift the ban')
        ->call('acceptAppeal');

    $player = $player->fresh();
    expect($player->hasRole(RoleName::Banned->value))->toBeFalse()
        ->and($player->hasRole(RoleName::User->value))->toBeTrue()
        ->and($conversation->fresh()->isClosed())->toBeTrue()
        ->and(Messages::unreadFor($player))->toBe(1);
});

test('the old office address leads to the messages', function () {
    $this->get('/office')->assertRedirect('/wiadomosci');
    $this->actingAs(User::factory()->create())->get('/wiadomosci')->assertOk()->assertSee('Wiadomości');
});

test('administrators get a push about a new player message, the player about the reply', function () {
    config(['webpush.vapid.public_key' => 'public', 'webpush.vapid.private_key' => 'private']);
    Notification::fake();
    Role::findOrCreate(RoleName::Admin->value, 'web');
    $admin = User::factory()->create();
    $admin->assignRole(RoleName::Admin->value);
    $admin->updatePushSubscription('https://push.example/admin', 'key', 'token', 'aes128gcm');
    $quiet = User::factory()->create();
    $quiet->forceFill(['push_prefs' => ['message' => false]])->save();
    $quiet->assignRole(RoleName::Admin->value);
    $quiet->updatePushSubscription('https://push.example/quiet', 'key', 'token', 'aes128gcm');
    $player = User::factory()->create();
    $player->updatePushSubscription('https://push.example/player', 'key', 'token', 'aes128gcm');

    $conversation = Messages::start($player, Conversation::OTHER, 'Pytanie ABC', 'Jak działa bonus?');
    Messages::send($conversation, $player, 'Jeszcze jedno.', fromAdmin: false);

    // Dwie wiadomości gracza, ten sam tag wątku: telefon pokazuje jedno powiadomienie.
    Notification::assertSentToTimes($admin, PushMessage::class, 2);
    Notification::assertNotSentTo($quiet, PushMessage::class);
    Notification::assertNotSentTo($player, PushMessage::class);

    Messages::send($conversation, $admin, 'Odpowiedź.', fromAdmin: true);
    Notification::assertSentToTimes($player, PushMessage::class, 1);
});
