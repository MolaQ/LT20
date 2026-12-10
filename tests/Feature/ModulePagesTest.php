<?php

use App\Support\Modules;

// Funkcje jako moduły (etap 4, 10.12.2026): wyłączona strona zwraca 404 i znika z linków w stopce i mapie strony.

beforeEach(fn () => cache()->flush());

test('a turned off page module returns 404 and disappears from the footer', function (string $module, string $route) {
    $this->get(route($route))->assertOk();

    Modules::set($module, false);

    $this->get(route($route))->assertNotFound();
    $this->get(route('faq'))->assertOk()->assertDontSee('href="'.route($route).'"', false);
    expect(Modules::links([[route($route), 'x'], [route('faq'), 'y']]))->toBe([[route('faq'), 'y']]);

    Modules::set($module, true);
    $this->get(route($route))->assertOk();
})->with([
    'awards' => [Modules::AWARDS, 'awards'],
    'hall of fame' => [Modules::HALL_OF_FAME, 'hall-of-fame'],
    'live studio' => [Modules::LIVE_STUDIO, 'live-studio'],
]);
