<?php

use App\Support\Engine;

// Stała karta twórcy gry w stopce (App\Support\Engine, 10.12.2026): na każdej publicznej stronie, z danych w kodzie.

test('every public page shows the game creator card in the footer', function () {
    expect(is_file(public_path(Engine::AUTHOR_PHOTO)))->toBeTrue()
        ->and(Engine::AUTHOR)->not->toBe('')
        ->and(Engine::AUTHOR_INITIALS)->not->toBe('');

    foreach (['home', 'rules', 'faq'] as $route) {
        $this->get(route($route))
            ->assertOk()
            ->assertSee('data-engine-author', false)
            ->assertSee(Engine::AUTHOR)
            ->assertSee(__('Game creator'))
            ->assertSee(asset(Engine::AUTHOR_PHOTO), false);
    }
});

test('the creator card does not depend on club settings', function () {
    config(['club.footer_author' => null, 'club.footer_author_url' => null]);

    $this->get(route('rules'))->assertOk()->assertSee(Engine::AUTHOR);
});

test('the creator card links to the author LinkedIn profile', function () {
    $this->get(route('faq'))->assertOk()->assertSee(Engine::AUTHOR_LINKEDIN, false);
});

test('the footer names the engine', function () {
    $response = $this->get(route('rules'))->assertOk()->assertSee(Engine::NAME.' v'.Engine::VERSION);

    if (filled(Engine::URL)) {
        $response->assertSee(Engine::URL, false);
    }
});
