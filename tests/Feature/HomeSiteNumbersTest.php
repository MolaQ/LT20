<?php

use App\Models\HallOfFameAward;
use App\Support\HomeStats;
use Livewire\Livewire;

// Liczby serwisu mają własny komponent (odświeżanie co minutę nie przelicza całej strony głównej) i krótką pamięć.

test('the site numbers render in their own component', function () {
    Livewire::test('pages::home.site-numbers')->assertSee(__('Tips given'))->assertSee(__('Trophies won'));
});

test('the site numbers are remembered for a minute', function () {
    $first = HomeStats::numbers();
    HallOfFameAward::query()->delete();

    expect(HomeStats::numbers())->toBe($first);
});
