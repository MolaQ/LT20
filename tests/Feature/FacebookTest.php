<?php

use App\Enums\MatchdayStatus;
use App\Enums\Permission;
use App\Enums\RoleName;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\User;
use App\Support\Facebook;
use App\Support\SocialAutoPost;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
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
