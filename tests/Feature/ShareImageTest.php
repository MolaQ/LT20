<?php

use App\Enums\PlayerPosition;
use App\Models\User;
use Illuminate\Support\Facades\Blade;

// Udostępnianie obrazka (18.11.2026): każdy kanał dostaje podpis „#LechTYPER lechtyper.pl”, w podglądzie jest kopiowanie
// obrazu z tekstem. Numer zawodnika: jedna klubowa karta dla wszystkich pozycji (03.12.2026).

test('the share button passes the hashtag and site address as the caption', function () {
    config(['premium.free' => true, 'club.hashtag' => 'LechTYPER', 'app.url' => 'https://lechtyper.pl']);
    $this->actingAs(User::factory()->create());

    $html = Blade::render('<x-share-image title="Gablota" />');

    expect($html)->toContain('#LechTYPER lechtyper.pl');
});

test('guests do not see the share button', function () {
    expect(Blade::render('<x-share-image title="Gablota" />'))->not->toContain('shareImage');
});

test('every position shares the club number card instead of a position colour', function () {
    $tones = PlayerPosition::tones();

    expect($tones)->toHaveKeys(PlayerPosition::values())
        ->and(array_unique($tones))->toBe(['goalkeeper' => 'shirt-no']);
});
