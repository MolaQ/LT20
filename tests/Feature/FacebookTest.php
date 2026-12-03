<?php

use App\Enums\CompetitionType;
use App\Enums\MatchdayStatus;
use App\Enums\Permission;
use App\Enums\RoleName;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\SocialSchedule;
use App\Models\User;
use App\Support\Facebook;
use App\Support\SocialAutoPost;
use App\Support\SocialGallery;
use App\Support\SocialSchedules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role;

// Strona gry na Facebooku (02.12.2026): podłączenie, automatyczne wpisy i wpis z podglądu grafiki.

function fbAdmin(): User
{
    PermissionModel::findOrCreate(Permission::DashboardAccess->value, 'web');
    Role::findOrCreate(RoleName::Admin->value, 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo(Permission::DashboardAccess->value);
    $admin->assignRole(RoleName::Admin->value);

    return $admin;
}

function fbConnect(): SocialAccount
{
    config(['services.facebook.app_id' => '123', 'services.facebook.app_secret' => 'secret']);

    return SocialAccount::create(['provider' => 'facebook', 'account_id' => '999', 'name' => 'Strona Testowa Fbx', 'token' => 'page-token']);
}

test('tipping open is posted once on the connected page', function () {
    fbConnect();
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => '1', 'post_id' => '999_1'])]);
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    Matchday::create(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Zagłębie Qwz', 'kickoff_at' => now()->addDays(2), 'status' => MatchdayStatus::Planned->value]);

    expect(SocialAutoPost::tick())->toBe(1)
        ->and(SocialAutoPost::tick())->toBe(0);

    $post = SocialPost::sole();
    expect($post->status)->toBe(SocialPost::PUBLISHED)
        ->and($post->kind)->toBe(SocialPost::OPEN)
        ->and($post->external_id)->toBe('999_1')
        ->and($post->message)->toContain('Zagłębie Qwz');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/999/') && str_contains($request->body(), 'page-token'));
});

test('a failed post is logged and tried again on the next run', function () {
    fbConnect();
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push(['error' => ['message' => 'Token wygasł']], 400)
        ->push(['id' => '1', 'post_id' => '999_2'])]);
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    Matchday::create(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Wisła Pkq', 'kickoff_at' => now()->addDay(), 'status' => MatchdayStatus::Planned->value]);

    expect(SocialAutoPost::tick())->toBe(0)
        ->and(SocialPost::first()->status)->toBe(SocialPost::FAILED)
        ->and(SocialPost::first()->error)->toBe('Token wygasł')
        ->and(SocialAutoPost::tick())->toBe(1);
});

test('nothing is posted without a connected page', function () {
    Http::fake();
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    Matchday::create(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Legia Vbn', 'kickoff_at' => now()->addDay(), 'status' => MatchdayStatus::Planned->value]);

    expect(SocialAutoPost::tick())->toBe(0);
    Http::assertNothingSent();
});

test('the administrator publishes a graphic from the share preview', function () {
    fbConnect();
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => '5', 'post_id' => '999_5'])]);

    $this->actingAs(fbAdmin())
        ->post(route('dashboard.facebook.publish'), ['image' => UploadedFile::fake()->image('g.png'), 'message' => 'Tabela po kolejce'])
        ->assertOk()
        ->assertJson(['ok' => true, 'url' => 'https://www.facebook.com/999_5']);

    expect(SocialPost::sole()->kind)->toBe(SocialPost::MANUAL);
});

test('a player cannot publish on the page', function () {
    fbConnect();
    Http::fake();

    // Bez dostępu do panelu: przekierowanie zamiast wpisu.
    $response = $this->actingAs(User::factory()->create())
        ->post(route('dashboard.facebook.publish'), ['image' => UploadedFile::fake()->image('g.png')]);

    expect($response->status())->toBeIn([302, 403])
        ->and(SocialPost::count())->toBe(0);
    Http::assertNothingSent();
});

test('the login callback connects the only managed page', function () {
    config(['services.facebook.app_id' => '123', 'services.facebook.app_secret' => 'secret']);
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'user-token']),
        'graph.facebook.com/*/me/accounts*' => Http::response(['data' => [['id' => '777', 'name' => 'LechTYPER Fby', 'access_token' => 'pt']]]),
    ]);

    $this->actingAs(fbAdmin())
        ->withSession(['facebook.state' => 'abc'])
        ->get(route('dashboard.facebook.callback', ['state' => 'abc', 'code' => 'kod']))
        ->assertRedirect(route('dashboard.social'));

    expect(Facebook::account()->name)->toBe('LechTYPER Fby')
        ->and(Facebook::account()->token)->toBe('pt');
});

test('the login callback rejects a wrong state', function () {
    config(['services.facebook.app_id' => '123', 'services.facebook.app_secret' => 'secret']);
    Http::fake();

    $this->actingAs(fbAdmin())
        ->withSession(['facebook.state' => 'abc'])
        ->get(route('dashboard.facebook.callback', ['state' => 'zly', 'code' => 'kod']))
        ->assertRedirect(route('dashboard.social'));

    expect(Facebook::account())->toBeNull();
    Http::assertNothingSent();
});

test('the panel page shows the connected page', function () {
    fbConnect();

    Livewire::actingAs(fbAdmin())->test('pages::dashboard.social')
        ->assertSee('Strona Testowa Fbx')
        ->set('autoOpen', false);

    expect(Facebook::account()->auto_open)->toBeFalse();
});

test('every post is signed with the hashtag and the site address', function () {
    config(['club.hashtag' => 'LechTYPER', 'app.url' => 'https://lechtyper.pl']);

    expect(Facebook::signed('Tabela ligi'))->toBe("Tabela ligi\n\n#LechTYPER lechtyper.pl")
        ->and(Facebook::signed("Gramy!\n#LechTYPER lechtyper.pl"))->toBe("Gramy!\n#LechTYPER lechtyper.pl")
        ->and(Facebook::signed('Wejdź na lechtyper.pl'))->toBe("Wejdź na lechtyper.pl\n\n#LechTYPER");
});

test('a graphic scheduled from the share preview is published once when its time comes', function () {
    fbConnect();
    Storage::fake('local');
    config(['club.hashtag' => 'LechTYPER', 'app.url' => 'https://lechtyper.pl']);
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => '7', 'post_id' => '999_7'])]);

    $this->actingAs(fbAdmin())
        ->post(route('dashboard.facebook.schedule'), [
            'image' => UploadedFile::fake()->image('g.png'),
            'message' => 'Najlepszy Ishak kolejki',
            'publish_at' => now()->addHour()->format('Y-m-d\TH:i'),
        ])
        ->assertOk()
        ->assertJson(['ok' => true]);

    $schedule = SocialSchedule::sole();
    expect(SocialSchedules::due())->toBe(0);
    Http::assertNothingSent();

    $this->travel(2)->hours();

    expect(SocialSchedules::due())->toBe(1)
        ->and(SocialSchedules::due())->toBe(0)
        ->and($schedule->fresh()->status)->toBe(SocialSchedule::PUBLISHED)
        ->and(SocialPost::sole()->message)->toBe("Najlepszy Ishak kolejki\n\n#LechTYPER lechtyper.pl");
    Storage::disk('local')->assertMissing($schedule->image_path);
});

test('the administrator schedules a table and can cancel it', function () {
    fbConnect();
    Http::fake();
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $legends = Competition::create(['season_id' => $season->id, 'type' => CompetitionType::Legends->value, 'name' => 'Liga Legend Xyq']);

    Livewire::actingAs(fbAdmin())->test('pages::dashboard.social')
        ->set('planSource', 'table')
        ->set('planCompetition', $legends->id)
        ->set('planAt', now()->addDay()->format('Y-m-d\TH:i'))
        ->call('schedule')
        ->assertHasNoErrors()
        ->assertSee('Liga Legend Xyq');

    $schedule = SocialSchedule::sole();
    expect($schedule->source)->toBe(SocialSchedule::TABLE)
        ->and($schedule->message)->toContain('Liga Legend Xyq');

    Livewire::actingAs(fbAdmin())->test('pages::dashboard.social')->call('cancelSchedule', $schedule->id);

    expect($schedule->fresh()->status)->toBe(SocialSchedule::CANCELLED);
    Http::assertNothingSent();
});

test('the administrator picks one of several managed pages', function () {
    config(['services.facebook.app_id' => '123', 'services.facebook.app_secret' => 'secret']);
    session(['facebook.pages' => [
        ['id' => '111', 'name' => 'Inna Strona Qaz', 'access_token' => 't1'],
        ['id' => '222', 'name' => 'Lechtyper Wsx', 'access_token' => 't2'],
    ]]);

    Livewire::actingAs(fbAdmin())->test('pages::dashboard.social')
        ->assertSeeHtml("choosePage('222')")
        ->call('choosePage', '222');

    expect(Facebook::account()->name)->toBe('Lechtyper Wsx')
        ->and(Facebook::account()->token)->toBe('t2')
        ->and(session('facebook.pages'))->toBeNull();
});

test('the graphics gallery lists the site pages with shareable graphics', function () {
    fbConnect();
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    Competition::create(['season_id' => $season->id, 'type' => CompetitionType::League->value, 'tier' => 1, 'name' => 'Ekstraklasa Gal']);

    $urls = array_column(SocialGallery::sources(), 'url');
    expect($urls)->toContain(route('home'))
        ->toContain(route('results', ['season_slug' => 'sezon-1', 'competition_slug' => 'ekstraklasa', 'round_slug' => 'kolejka-1']));

    Livewire::actingAs(fbAdmin())->test('pages::dashboard.social')
        ->assertSee('Graphics gallery')
        ->assertSeeHtml('fbGallery(');
});
