<?php

use App\Enums\CompetitionType;
use App\Enums\League;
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
use App\Support\Instagram;
use App\Support\SocialAutoPost;
use App\Support\SocialGallery;
use App\Support\SocialSchedules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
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
        'graph.facebook.com/*/777*' => Http::response(['id' => '777', 'instagram_business_account' => ['id' => '555', 'username' => 'lechtyper_igx']]),
    ]);

    $this->actingAs(fbAdmin())
        ->withSession(['facebook.state' => 'abc'])
        ->get(route('dashboard.facebook.callback', ['state' => 'abc', 'code' => 'kod']))
        ->assertRedirect(route('dashboard.social'));

    expect(Facebook::account()->name)->toBe('LechTYPER Fby')
        ->and(Facebook::account()->token)->toBe('pt')
        ->and(Instagram::account()->name)->toBe('@lechtyper_igx')
        ->and(Instagram::account()->account_id)->toBe('555');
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
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => '222'])]);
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
        ->assertSee('Publishing queue')
        ->assertSeeHtml('fbGallery(JSON.parse(')
        ->assertDontSeeHtml('@js(');
});

test('a post with a graphic also goes to the linked Instagram as a JPEG', function () {
    fbConnect();
    Storage::fake('local');
    SocialAccount::create(['provider' => 'instagram', 'account_id' => '555', 'name' => '@lechtyper', 'token' => 'page-token']);
    Http::fake([
        'graph.facebook.com/*/999/photos' => Http::response(['id' => '1', 'post_id' => '999_1']),
        'graph.facebook.com/*/555/media_publish' => Http::response(['id' => 'm1']),
        'graph.facebook.com/*/555/media' => Http::response(['id' => 'c1']),
        'graph.facebook.com/*/c1*' => Http::response(['status_code' => 'FINISHED']),
        'graph.facebook.com/*/m1*' => Http::response(['permalink' => 'https://www.instagram.com/p/abc/']),
    ]);
    $png = UploadedFile::fake()->image('g.png', 40, 40)->get();

    Facebook::publish('Tabela ligi', $png);

    $ig = SocialPost::where('provider', 'instagram')->sole();
    expect($ig->status)->toBe(SocialPost::PUBLISHED)
        ->and($ig->url())->toBe('https://www.instagram.com/p/abc/')
        ->and(Storage::disk('local')->allFiles(Instagram::DIR))->toBe([]);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/555/media') && str_contains((string) $request['image_url'], '/media/ig/'));
});

test('a text-only post and a switched-off Instagram stay on Facebook', function () {
    fbConnect();
    SocialAccount::create(['provider' => 'instagram', 'account_id' => '555', 'name' => '@lechtyper', 'token' => 'page-token', 'enabled' => false]);
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => '1', 'post_id' => '999_1'])]);

    Facebook::publish('Sam tekst');
    Facebook::publish('Z grafiką', UploadedFile::fake()->image('g.png', 20, 20)->get());

    expect(SocialPost::where('provider', 'instagram')->count())->toBe(0);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/555/'));
});

test('the old panel address redirects to the social media panel', function () {
    $this->actingAs(fbAdmin())->get('/panel/facebook')->assertRedirect('/panel/media');
    expect(route('dashboard.facebook.callback'))->toEndWith('/panel/facebook/callback');
});

test('the publishing calendar shows the week and edits a scheduled post', function () {
    fbConnect();
    Storage::fake('local');
    $at = now()->startOfWeek()->addDays(2)->setTime(18, 0);
    if ($at->isPast()) {
        $at = now()->startOfWeek()->addWeek()->addDays(2)->setTime(18, 0);
    }
    $schedule = SocialSchedules::image('png', 'Plan kalendarza', Carbon::instance($at), null);
    SocialPost::create(['provider' => 'instagram', 'kind' => SocialPost::MANUAL, 'message' => 'Wpis z Insta', 'status' => SocialPost::PUBLISHED, 'external_id' => 'https://www.instagram.com/p/x/']);

    $week = $at->isSameWeek(now()) ? 0 : 1;
    $admin = fbAdmin();
    $component = Livewire::actingAs($admin)->test('pages::dashboard.social')
        ->call('shiftWeek', $week)
        ->assertSee('Plan kalendarza')
        ->assertSeeHtml(route('dashboard.facebook.schedule-image', $schedule));
    if ($week === 0) {
        $component->assertSee('Wpis z Insta');
    }

    $component->call('editSchedule', $schedule->id)
        ->set('editAt', $at->copy()->addDay()->format('Y-m-d\TH:i'))
        ->set('editMessage', 'Nowy tekst')
        ->call('saveSchedule')
        ->assertHasNoErrors();

    expect($schedule->fresh()->message)->toBe('Nowy tekst')
        ->and($schedule->fresh()->publish_at->isSameDay($at->copy()->addDay()))->toBeTrue();

    $this->actingAs($admin)->get(route('dashboard.facebook.schedule-image', $schedule))->assertOk();
});

test('backyard leagues come last in their own group, loaded on demand', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    Competition::create(['season_id' => $season->id, 'type' => CompetitionType::League->value, 'tier' => League::Podworkowa->value, 'division' => 1, 'name' => 'Podwórko']);
    Competition::create(['season_id' => $season->id, 'type' => CompetitionType::League->value, 'tier' => 1, 'name' => 'Ekstraklasa Gal']);

    $sources = SocialGallery::sources();
    $last = end($sources);
    expect($last['lazy'] ?? false)->toBeTrue()
        ->and($last['url'])->toContain('liga-podworkowa-1-1')
        ->and(collect($sources)->where('lazy', true)->count())->toBe(1)
        ->and(collect($sources)->firstWhere('label', 'Ekstraklasa Gal'))->not->toHaveKey('lazy');
});

test('the Instagram image is a 4:5 portrait JPEG with the whole graphic inside', function () {
    $wide = UploadedFile::fake()->image('wide.png', 1200, 630)->get();
    $tall = UploadedFile::fake()->image('tall.png', 800, 2000)->get();

    foreach ([$wide, $tall] as $png) {
        $size = getimagesizefromstring(Instagram::jpeg($png));
        expect($size[0])->toBe(1080)
            ->and($size[1])->toBe(1350)
            ->and($size['mime'])->toBe('image/jpeg');
    }
});

test('several gallery graphics scheduled together go out as one album', function () {
    fbConnect();
    Storage::fake('local');
    Http::fake([
        'graph.facebook.com/*/999/photos' => Http::sequence()->push(['id' => 'g1'])->push(['id' => 'g2'])->push(['id' => 'g3'])->push(['id' => 'g4']),
        'graph.facebook.com/*/999/feed' => Http::response(['id' => '999_88']),
    ]);

    $this->actingAs(fbAdmin())
        ->post(route('dashboard.facebook.schedule'), [
            'images' => collect(range(1, 4))->map(fn ($i) => UploadedFile::fake()->image('g'.$i.'.png'))->all(),
            'message' => 'Liga Mistrzów: wszystkie grupy',
            'publish_at' => now()->addHour()->format('Y-m-d\TH:i'),
        ])
        ->assertOk()
        ->assertJson(['ok' => true]);

    $schedule = SocialSchedule::sole();
    expect($schedule->images)->toHaveCount(4)
        ->and($schedule->image_path)->toBe($schedule->images[0]);

    $this->travel(2)->hours();
    SocialSchedules::due();

    expect($schedule->fresh()->status)->toBe(SocialSchedule::PUBLISHED)
        ->and(SocialPost::where('provider', 'facebook')->sole()->external_id)->toBe('999_88');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/999/feed') && str_contains((string) $request['attached_media[3]'], 'g4'));
});

test('+ Queue without a date puts the graphic in the next free slot after the last queued post', function () {
    fbConnect();
    Storage::fake('local');
    Carbon::setTestNow(Carbon::parse('2026-12-07 10:10'));
    SocialSchedules::image('png', 'Pierwszy', Carbon::parse('2026-12-07 12:00'));

    $this->actingAs(fbAdmin())
        ->post(route('dashboard.facebook.schedule'), ['image' => UploadedFile::fake()->image('g.png'), 'message' => 'Drugi'])
        ->assertOk()
        ->assertJson(['ok' => true]);

    expect(SocialSchedule::where('message', 'Drugi')->sole()->publish_at->format('Y-m-d H:i'))->toBe('2026-12-07 12:30');
    Carbon::setTestNow();
});

test('dragging queued posts swaps their times and each post can skip Facebook or Instagram', function () {
    fbConnect();
    Storage::fake('local');
    $a = SocialSchedules::image('png', 'A', Carbon::now()->addHour());
    $b = SocialSchedules::image('png', 'B', Carbon::now()->addHours(2));
    [$first, $second] = [$a->publish_at, $b->publish_at];

    Livewire::actingAs(fbAdmin())->test('pages::dashboard.social')
        ->call('reorderSchedules', [$b->id, $a->id])
        ->call('toggleScheduleNetwork', $a->id, 'facebook');

    expect($b->fresh()->publish_at->equalTo($first))->toBeTrue()
        ->and($a->fresh()->publish_at->equalTo($second))->toBeTrue()
        ->and($a->fresh()->networks)->toBe(['instagram'])
        ->and($a->fresh()->wants('facebook'))->toBeFalse()
        ->and($b->fresh()->networks)->toBeNull();
});

test('a post meant only for Instagram does not go to Facebook', function () {
    fbConnect();
    Http::fake();

    $post = Facebook::publish('Tylko Instagram', 'png', null, SocialPost::MANUAL, null, null, ['instagram']);

    // Instagram nie jest podłączony: nic nie idzie do Facebooka, a dziennik mówi dlaczego.
    Http::assertNothingSent();
    expect($post->status)->toBe(SocialPost::FAILED)
        ->and($post->provider)->toBe('instagram');
});

test('an Instagram request limit pauses Instagram and puts its part of the post back in the queue', function () {
    fbConnect();
    Storage::fake('local');
    Carbon::setTestNow('2026-12-06 18:00');
    SocialAccount::create(['provider' => 'instagram', 'account_id' => '555', 'name' => '@lechtyper', 'token' => 'page-token']);
    Http::fake([
        'graph.facebook.com/*/999/photos' => Http::response(['id' => '1', 'post_id' => '999_1']),
        'graph.facebook.com/*/555/media' => Http::response(['error' => ['message' => 'Application request limit reached', 'code' => 4]], 400),
    ]);
    $schedule = SocialSchedules::image('png', 'Tabela', Carbon::now()->subMinute());

    SocialSchedules::due();

    $retry = SocialSchedule::where('status', SocialSchedule::PENDING)->sole();
    expect($schedule->fresh()->status)->toBe(SocialSchedule::PUBLISHED)
        ->and(Instagram::pausedUntil())->not->toBeNull()
        ->and($retry->networks)->toBe(['instagram'])
        ->and($retry->publish_at->format('H:i'))->toBe('19:05')
        ->and(Storage::disk('local')->exists($retry->image_path))->toBeTrue();

    // W czasie przerwy wpis tylko na Instagram czeka dalej, bez zapytań do Meta.
    $retry->forceFill(['publish_at' => Carbon::now()->subMinute()])->save();
    SocialSchedules::due();

    expect($retry->fresh()->status)->toBe(SocialSchedule::PENDING)
        ->and($retry->fresh()->publish_at->format('H:i'))->toBe('19:05');
    Http::assertSentCount(2);
    Carbon::setTestNow();
});
