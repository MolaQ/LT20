<?php

use App\Models\Fixture;
use App\Support\ClubText;

// Teksty bez wpisanego klubu (etap 4, 10.12.2026): znaczniki w lang/pl.json wypełniane z ustawień klubu.

test('texts use the club names from the settings', function () {
    app()->setLocale('pl');
    config([
        'club.short_name' => 'Legia', 'club.short_name_genitive' => 'Legii',
        'club.name' => 'Legia Warszawa', 'club.name_genitive' => 'Legii Warszawa',
        'club.brand.prefix' => '#Legia', 'club.brand.suffix' => 'TYPER', 'app.url' => 'https://www.legiatyper.pl',
    ]);

    expect(__('Lech match'))->toBe('Mecz Legii')
        ->and(__('Lech Poznań predictor'))->toBe('Typer Legii Warszawa')
        ->and(__('My LechTYPER'))->toBe('Mój #LegiaTYPER')
        ->and(ClubText::domain())->toBe('legiatyper.pl')
        ->and(Fixture::virtualOpponent())->toBe('Legia Warszawa');
});

test('no Polish translation has the club name written in', function () {
    $texts = json_decode((string) file_get_contents(lang_path('pl.json')), true);
    $allowed = ['The game name is the prefix and the suffix, e.g. #Lech + TYPER.'];

    // Znaczniki typu :lech (liczby z kodu) nie są nazwą klubu.
    $left = collect($texts)->except($allowed)->filter(fn ($text) => preg_match('/lech|kolejorz/i', (string) preg_replace('/:\w+/', '', (string) $text)));

    expect($left->keys()->all())->toBe([]);
});

test('a placeholder passed to the translation wins over the club name', function () {
    app()->setLocale('pl');

    expect(__('Predictor game for :club fans', ['club' => 'X']))->not->toContain(':club');
    expect(__('The domain :domain does not receive email. Check the address.', ['domain' => 'abc.pl']))->toContain('abc.pl');
});
