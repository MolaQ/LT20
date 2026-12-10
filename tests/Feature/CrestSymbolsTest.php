<?php

use App\Models\User;
use App\Support\Crest;
use App\Support\CrestRaster;
use App\Support\Crests;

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

test('a crest can have no symbol and new crests start without one', function () {
    $spec = ['shape' => 'flat-heater', 'division' => 'pale', 'primary' => 'navy', 'secondary' => 'white', 'border' => 'black', 'symbol' => Crest::NO_SYMBOL, 'ink' => 'navy'];

    expect(Crests::clean($spec)['symbol'] ?? null)->toBe(Crest::NO_SYMBOL)
        ->and(Crest::svg($spec, 72))->not->toContain('fill-rule="evenodd"')
        ->and(Crests::random()['symbol'])->toBe(Crest::NO_SYMBOL)
        ->and(Crest::symbolKey('no-such-symbol'))->toBeNull()
        ->and(Crests::clean(['symbol' => 'no-such-symbol'] + $spec))->toBeNull();
});

test('existing crests lose their symbol in the migration', function () {
    $user = User::factory()->create(['crest' => ['shape' => 'flat-heater', 'division' => 'pale', 'primary' => 'navy', 'secondary' => 'white', 'border' => 'black', 'symbol' => 'star', 'ink' => 'white']]);

    (include database_path('migrations/2026_12_10_000020_clear_crest_symbols.php'))->up();

    expect($user->fresh()->crest['symbol'])->toBe(Crest::NO_SYMBOL)
        ->and($user->fresh()->crest['primary'])->toBe('navy');
});

test('every symbol can be drawn by the server renderer', function () {
    foreach (array_keys(Crest::SYMBOLS) as $key) {
        $image = CrestRaster::render(['shape' => 'flat-heater', 'division' => 'plain', 'primary' => 'navy', 'secondary' => 'navy', 'border' => 'white', 'symbol' => $key, 'ink' => 'white'], 40);
        expect(imagesx($image))->toBe(40);
    }
});

test('the editor lists the symbols on their own and offers the symbol colour only with a symbol', function () {
    expect(Crest::symbolSvg('fox'))->toContain(Crest::SYMBOLS['fox'][1])
        ->and(Crest::symbolSvg(Crest::NO_SYMBOL))->toBe('');

    config(['premium.free' => true]);
    $user = User::factory()->create();
    $editor = Livewire\Livewire::actingAs($user)->test('pages::settings.crest-editor')
        ->set('spec.symbol', Crest::NO_SYMBOL)
        ->assertSee(__('No symbol'))
        ->assertDontSee(__('Symbol colour'))
        ->call('pick', 'symbol', 'fox')
        ->assertSee(__('Symbol colour'))
        ->assertSee(Crest::SYMBOLS['fox'][0]);

    expect(Crests::contrasts($editor->get('spec.primary'), $editor->get('spec.ink')))->toBeTrue();
});
