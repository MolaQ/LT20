<?php

use App\Enums\SeasonStatus;
use App\Models\HallOfFameAward;
use App\Models\Season;
use App\Support\HomeStats;
use Livewire\Livewire;

// Liczby serwisu mają własny komponent (odświeżanie co minutę nie przelicza całej strony głównej) i krótką pamięć.

test('the site numbers render in their own component', function () {
    Livewire::test('pages::home.site-numbers')->assertSee(__('Tips given'))->assertSee(__('Trophies won'));
});

test('the site numbers are remembered for a minute', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    HallOfFameAward::create(['season_id' => $season->id, 'kind' => 'champion', 'trophy' => 'ekstraklasa', 'points' => 10]);
    $trophies = fn () => collect(HomeStats::numbers())->firstWhere('icon', 'trophy')['value'];

    expect($trophies())->toBe(1);

    HallOfFameAward::create(['season_id' => $season->id, 'kind' => 'champion', 'trophy' => 'cup', 'points' => 10]);
    $this->travel(30)->seconds();
    expect($trophies())->toBe(1);

    $this->travel(31)->seconds();
    expect($trophies())->toBe(2);
});
