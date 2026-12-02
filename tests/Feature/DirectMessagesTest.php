<?php

use App\Models\DirectMessage;
use App\Models\MessageReport;
use App\Models\User;
use App\Support\DirectMessages;
use Livewire\Livewire;

// Wiadomości gracz ↔ gracz (02.12.2026): zakładka „Gracze” na stronie Wiadomości.

test('a player writes to another player from the team profile link and the reply is unread', function () {
    $alice = User::factory()->create(['team_name' => 'Kopacze Zyx']);
    $bob = User::factory()->create(['team_name' => 'Sokoły Qwv']);

    Livewire::actingAs($alice)->test('pages::home.player-chat', ['to' => $bob->id])
        ->assertSee('Sokoły Qwv')
        ->set('reply', 'Cześć, gramy w pucharze!')
        ->call('send')
        ->assertHasNoErrors();

    $thread = DirectMessages::find($alice->id, $bob->id);
    expect($thread)->not->toBeNull()
        ->and(DirectMessages::unreadFor($bob))->toBe(1)
        ->and(DirectMessages::unreadFor($alice))->toBe(0);

    Livewire::actingAs($bob)->test('pages::home.player-chat', ['threadId' => $thread->id])
        ->assertSee('Cześć, gramy w pucharze!');

    expect(DirectMessages::unreadFor($bob))->toBe(0);
});

test('nobody can write to themselves or read a conversation of others', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();
    $eve = User::factory()->create();

    expect(fn () => DirectMessages::send($alice, $alice, 'Hej'))->toThrow(DomainException::class);

    $message = DirectMessages::send($alice, $bob, 'Tajna wiadomość Plk');

    Livewire::actingAs($eve)->test('pages::home.player-chat', ['threadId' => $message->direct_thread_id])
        ->assertDontSee('Tajna wiadomość Plk')
        ->assertSet('threadId', null);
});

test('a block stops writing both ways until it is lifted', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();

    DirectMessages::block($alice, $bob->id);

    expect(fn () => DirectMessages::send($bob, $alice, 'Hej'))->toThrow(DomainException::class)
        ->and(fn () => DirectMessages::send($alice, $bob, 'Hej'))->toThrow(DomainException::class);

    DirectMessages::unblock($alice, $bob->id);

    expect(DirectMessages::send($bob, $alice, 'Już można')->body)->toBe('Już można');
});

test('a reported message can be removed by the administrator', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();
    $message = DirectMessages::send($alice, $bob, 'Obraźliwy tekst Mnb');

    expect(fn () => DirectMessages::report($message, $alice, null))->toThrow(DomainException::class);

    $report = DirectMessages::report($message, $bob, 'Wyzywa');
    expect(DirectMessages::openReports())->toBe(1);

    DirectMessages::resolve($report, remove: true);

    expect($message->fresh()->removed_at)->not->toBeNull()
        ->and($report->fresh()->outcome)->toBe(MessageReport::REMOVED)
        ->and(DirectMessages::openReports())->toBe(0);

    Livewire::actingAs($bob)->test('pages::home.player-chat', ['threadId' => $message->direct_thread_id])
        ->assertDontSee('Obraźliwy tekst Mnb')
        ->assertSee('Message removed by the administrator');
});

test('the sending limit stops flooding', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();

    for ($i = 0; $i < DirectMessages::SEND_LIMIT; $i++) {
        DirectMessages::send($alice, $bob, "Wiadomość {$i}");
    }

    expect(fn () => DirectMessages::send($alice, $bob, 'Jeszcze jedna'))->toThrow(DomainException::class)
        ->and(DirectMessage::count())->toBe(DirectMessages::SEND_LIMIT);
});
