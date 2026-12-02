<?php

use App\Enums\BannerSlot;
use App\Enums\Permission;
use App\Models\BannerCampaign;
use App\Models\BannerStat;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;

// Nowy wygląd grupy „Treści” w panelu (2.12.2026): banery partnerów, sponsorzy i teksty stron z banerem i liczbami.

test('the partner banners page sums views and clicks of 30 days with the click rate', function () {
    $campaign = BannerCampaign::create([
        'name' => 'KKSLech.com', 'slot' => BannerSlot::Panel->value, 'title' => 'Newsy o Lechu',
        'image_path' => 'banners/a.jpg', 'url' => 'https://kkslech.com', 'weight' => 1,
    ]);
    BannerStat::create(['banner_campaign_id' => $campaign->id, 'day' => now()->toDateString(), 'views' => 200, 'clicks' => 5]);

    Livewire::actingAs(User::factory()->create())->test('pages::dashboard.banners')
        ->assertSee('Views in 30 days')
        ->assertSee('2,5%');
});

test('the sponsors and guide pages show their banners', function () {
    Livewire::actingAs(User::factory()->create())->test('pages::dashboard.sponsors')->assertSee('Competitions with a sponsor');
    PermissionModel::findOrCreate(Permission::NewsCreate->value, 'web');
    $editor = User::factory()->create();
    $editor->givePermissionTo(Permission::NewsCreate->value);
    Livewire::actingAs($editor)->test('pages::dashboard.guide')->assertSee('Search in titles and texts...');
});
