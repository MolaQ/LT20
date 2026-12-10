<?php

use App\Support\BotNames;

// Neutralne nazwy botów dla nowego klubu (10.12.2026).

test('a new club gets 520 neutral unique bot names', function () {
    $names = BotNames::neutral();

    expect($names)->toHaveCount(BotNames::COUNT)
        ->and(array_unique($names))->toHaveCount(BotNames::COUNT)
        ->and(collect($names)->filter(fn ($n) => preg_match('/lech|kolejorz|pozna/i', $n) || mb_strlen($n) < 3 || mb_strlen($n) > 40))->toBeEmpty();

    config(['club.new_install' => true]);
    expect(BotNames::all())->toBe($names);
});
