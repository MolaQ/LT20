<?php

use App\Enums\SeasonStatus;
use App\Models\Season;
use App\Support\ResponsiveImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// Lżejsze kopie WebP banerów (PageSpeed na telefonie): srcset, wymiary i priorytet grafiki LCP.

test('a stored banner gets webp copies in a srcset', function () {
    if (! function_exists('imagewebp')) {
        $this->markTestSkipped('GD without WebP.');
    }
    Storage::fake('public');
    Storage::disk('public')->putFileAs('banners', UploadedFile::fake()->image('szeroki.jpg', 1920, 400), 'szeroki.jpg');

    $img = ResponsiveImage::forUrl(asset('storage/banners/szeroki.jpg'));

    expect($img['width'])->toBe(1920)
        ->and($img['height'])->toBe(400)
        ->and($img['srcset'])->toContain('480w')->toContain('1920w')->toContain('.webp');
    expect(Storage::disk('public')->files('responsive'))->toHaveCount(5);
});

test('foreign or missing images are left as they are', function () {
    Storage::fake('public');

    expect(ResponsiveImage::forUrl('https://example.com/a.jpg')['srcset'])->toBeNull()
        ->and(ResponsiveImage::forUrl(asset('storage/banners/brak.jpg'))['srcset'])->toBeNull()
        ->and(ResponsiveImage::forUrl(null)['width'])->toBeNull();
});

test('the season banner on the home page loads with high priority', function () {
    Storage::fake('public');
    Storage::disk('public')->putFileAs('sponsors', UploadedFile::fake()->image('baner.jpg', 1600, 400), 'baner.jpg');
    Season::create(['number' => 1, 'status' => SeasonStatus::Active->value, 'sponsor_banner_path' => 'sponsors/baner.jpg']);

    $this->get(route('home'))->assertOk()
        ->assertSee('storage/sponsors/baner.jpg', false)
        ->assertSee('fetchpriority="high"', false)
        ->assertSee('width="1600" height="400"', false);
});
