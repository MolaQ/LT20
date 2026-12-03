<?php

use App\Enums\CompetitionType;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\Season;
use App\Models\SocialAccount;

test('debug gallery html', function () {
    fbConnect();
    SocialAccount::create(['provider' => 'instagram', 'account_id' => '555', 'name' => '@lechtyper', 'token' => 'page-token']);
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    Competition::create(['season_id' => $season->id, 'type' => CompetitionType::League->value, 'tier' => 1, 'name' => 'Ekstraklasa Gal']);
    $html = $this->actingAs(fbAdmin())->get('/panel/media')->getContent();
    $i = strpos($html, 'fbGallery');
    fwrite(STDERR, "\n=====GALLERY=====\n".substr($html, max(0, $i - 300), 2500)."\n=====END=====\n");
    file_put_contents('/tmp/x', '');
    expect(true)->toBeTrue();
});
