<?php

use App\Support\Crest;
use App\Support\CrestRaster;
use App\Support\Crests;
use App\Support\CrestSymbols;

// Symbole w środku herbu (10.12.2026): płaskie, wyśrodkowane w polu herbu, z ramką do skalowania i źródłem.

test('every crest symbol has a name, a path, a frame and a source', function () {
    expect(Crest::symbols())->toBeTrue()
        ->and(count(Crest::SYMBOLS))->toBe(91);

    foreach (Crest::SYMBOLS as $key => [$name, $path, $box, $source]) {
        expect($name)->not->toBe('', $key)
            ->and($path)->toMatch('/^[Mm]/')
            ->and($box[2])->toBeGreaterThan(0)
            ->and($box[3])->toBeGreaterThan(0)
            ->and($source)->not->toBe('');
    }
});

test('a symbol is scaled into the same square in the middle of the shield', function () {
    foreach (array_keys(Crest::SYMBOLS) as $key) {
        [, $scale, $tx, $ty] = Crest::placement($key);
        [, , [$x, $y, $w, $h]] = Crest::SYMBOLS[$key];

        expect(round(max($w, $h) * $scale, 3))->toBe(50.0)
            ->and(round($tx + ($x + $w / 2) * $scale, 3))->toBe(50.0)
            ->and(round($ty + ($y + $h / 2) * $scale, 3))->toBe(56.0);
    }
});

test('the crest shows the symbol without a halo', function () {
    $svg = Crest::svg(['shape' => 'flat-heater', 'division' => 'plain', 'primary' => 'navy', 'secondary' => 'white', 'border' => 'white', 'symbol' => 'fox', 'ink' => 'gold'], 72);

    expect($svg)->toContain(Crest::SYMBOLS['fox'][1])
        ->and($svg)->not->toContain('paint-order');
});

test('old symbol keys still draw a symbol and pass the editor check', function () {
    foreach (CrestSymbols::LEGACY as $old => $new) {
        expect(Crest::symbolKey($old))->toBe($new)
            ->and(array_key_exists($new, Crest::SYMBOLS))->toBeTrue();
    }
    expect(Crest::symbolKey('no-such-symbol'))->toBeNull();

    $spec = ['shape' => 'flat-heater', 'division' => 'pale', 'primary' => 'navy', 'secondary' => 'white', 'border' => 'black', 'symbol' => 'wings', 'ink' => 'gold'];
    expect(Crests::clean($spec)['symbol'] ?? null)->toBe('bird');
});

test('every symbol can be drawn by the server renderer', function () {
    foreach (array_keys(Crest::SYMBOLS) as $key) {
        $image = CrestRaster::render(['shape' => 'flat-heater', 'division' => 'plain', 'primary' => 'navy', 'secondary' => 'navy', 'border' => 'white', 'symbol' => $key, 'ink' => 'white'], 40);
        expect(imagesx($image))->toBe(40);
    }
});
