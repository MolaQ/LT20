<?php

use App\Enums\Permission;
use App\Models\Bot;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\User;
use App\Notifications\PushMessage;
use App\Support\Crest;
use App\Support\Crests;
use App\Support\Modules;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;

// Herby drużyn (App\Support\Crests, 09.12.2026): losowanie z zasadami kolorów, unikalny rdzeń, wspólny herb botów,
// zapis z edytora (gracz premium i administrator) i wyłączanie modułem.

beforeEach(function () {
    // Mapa herbów siedzi w pamięci statycznej i w cache: każdy test zaczyna od czystej.
    (new ReflectionProperty(Crests::class, 'map'))->setValue(null, null);
    Cache::flush();
});

test('a random crest uses known parts, two different field colours and a muted border', function () {
    $muted = ['black', 'graphite', 'navy', 'grey', 'silver'];

    foreach (range(1, 300) as $i) {
        $spec = Crests::random();
        $field = $spec['division'] === 'plain' ? [$spec['primary']] : [$spec['primary'], $spec['secondary']];

        expect(Crests::clean($spec))->not->toBeNull()
            ->and(array_key_exists($spec['shape'], Crest::SHAPES))->toBeTrue()
            ->and(array_key_exists($spec['division'], Crest::DIVISIONS))->toBeTrue();

        if ($spec['border'] === 'white') {
            // Biała obwódka tylko przy bieli w polu i nie na białym polu.
            expect($field)->toContain('white')->and($spec['primary'])->not->toBe('white');
        } elseif (! in_array($spec['border'], $field, true)) {
            expect($muted)->toContain($spec['border']);
        }

        if ($spec['division'] === 'plain') {
            expect($spec['primary'])->not->toBeIn(['white', 'silver']);
        }
    }
});

test('the cleaner rejects unknown parts and a second colour equal to the first', function () {
    $spec = ['shape' => 'flat-heater', 'division' => 'pale', 'primary' => 'navy', 'secondary' => 'white', 'border' => 'black', 'symbol' => 'star', 'ink' => 'white'];

    expect(Crests::clean($spec))->toBe($spec)
        ->and(Crests::clean(['shape' => 'nope'] + $spec))->toBeNull()
        ->and(Crests::clean(['secondary' => 'navy'] + $spec))->toBeNull()
        ->and(Crests::clean(['division' => 'plain', 'border' => 'navy'] + $spec))->toBeNull()
        ->and(Crests::core(['division' => 'plain'] + $spec))->toBe('flat-heater:plain:navy:-');
});

test('every player gets a crest once, with a core no other team has', function () {
    $players = User::factory()->count(30)->create();

    expect(Crests::fill())->toBe(30)
        ->and(Crests::fill())->toBe(0);

    $cores = User::query()->pluck('crest_core');
    expect($cores->filter()->count())->toBe(30)
        ->and($cores->unique()->count())->toBe(30);

    // Herb zostaje na stałe: kolejne odczyty dają to samo.
    $first = $players->first()->fresh();
    expect(Crests::of($first))->toBe($first->crest)
        ->and(Crests::ofUser($first->id))->toBe($first->crest);
});

test('all bots share one grey crest and nothing is saved for them', function () {
    $season = Season::create(['number' => 1, 'status' => 'active']);
    $bot = Bot::create(['sort_order' => 1, 'name' => 'Bot Ekstraklasy', 'is_active' => true]);
    $slot = SeasonTeam::create(['season_id' => $season->id, 'position' => 1, 'bot_id' => $bot->id]);

    expect(Crests::of($bot))->toBe(Crests::BOT)
        ->and(Crests::of($slot))->toBe(Crests::BOT)
        ->and(Crests::ofUser(null, true))->toBe(Crests::BOT)
        ->and(Crests::ofUser(null))->toBeNull()
        ->and(Crest::svg(Crests::BOT, 24))->toContain('<svg');
});

test('saving a crest refuses a core taken by another team and marks who changed it', function () {
    [$me, $other] = User::factory()->count(2)->create()->all();
    $spec = ['shape' => 'flat-heater', 'division' => 'pale', 'primary' => 'navy', 'secondary' => 'white', 'border' => 'black', 'symbol' => 'star', 'ink' => 'white'];

    expect(Crests::save($other, $spec))->toBeTrue()
        ->and(Crests::available($spec, $me))->toBeFalse()
        ->and(Crests::save($me, $spec))->toBeFalse()
        // Inna obwódka nie wystarcza: rdzeń to kształt, podział i kolory pola.
        ->and(Crests::save($me, ['border' => 'grey'] + $spec))->toBeFalse()
        ->and(Crests::save($me, ['secondary' => 'sky'] + $spec))->toBeTrue()
        ->and($me->fresh()->crest_by_user_at)->not->toBeNull();

    // Zmiana przez administratora czyści znacznik.
    expect(Crests::save($me, ['secondary' => 'gold'] + $spec, false))->toBeTrue()
        ->and($me->fresh()->crest_by_user_at)->toBeNull()
        ->and(Crests::of($me->fresh())['secondary'])->toBe('gold');
});

test('the crest component draws nothing while the module is off', function () {
    $user = User::factory()->create();

    Modules::set(Modules::CRESTS, false);
    expect(Blade::render('<x-crest :team="$team" :size="20" />', ['team' => $user]))->not->toContain('<svg');

    Modules::set(Modules::CRESTS, true);
    expect(Blade::render('<x-crest :team="$team" :size="20" />', ['team' => $user]))->toContain('<svg');
});

test('a premium player saves an own crest, a player without premium cannot', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::settings.crest-editor')
        ->call('save')->assertForbidden();

    config(['premium.free' => true]);
    Livewire::actingAs($user)->test('pages::settings.crest-editor')
        ->set('spec', ['shape' => 'round-heater', 'division' => 'hoops', 'primary' => 'red', 'secondary' => 'white', 'border' => 'black', 'symbol' => 'ball', 'ink' => 'white'])
        ->call('save')->assertHasNoErrors()->assertDispatched('crest-saved');

    expect($user->fresh()->crest['division'])->toBe('hoops')
        ->and($user->fresh()->crest_by_user_at)->not->toBeNull();
});

test('the admin page lists crests and an administrator edits a team crest', function () {
    foreach ([Permission::DashboardAccess, Permission::SeasonList, Permission::SeasonEdit] as $permission) {
        PermissionModel::findOrCreate($permission->value, 'web');
    }
    $admin = User::factory()->create();
    $admin->givePermissionTo([Permission::DashboardAccess->value, Permission::SeasonList->value, Permission::SeasonEdit->value]);
    $player = User::factory()->create(['team_name' => 'Herbowi Kolejorze']);

    $this->actingAs($admin)->get(route('dashboard.crests'))->assertOk()
        ->assertSee(__('Team crests'))->assertSee('Herbowi Kolejorze');

    Livewire::actingAs($admin)->test('pages::settings.crest-editor', ['userId' => $player->id])
        ->set('spec', ['shape' => 'flat-point', 'division' => 'quarterly', 'primary' => 'green', 'secondary' => 'white', 'border' => 'black', 'symbol' => 'ball', 'ink' => 'white'])
        ->call('save')->assertHasNoErrors();

    expect($player->fresh()->crest['division'])->toBe('quarterly')
        ->and($player->fresh()->crest_by_user_at)->toBeNull()
        ->and($admin->fresh()->crest['division'] ?? null)->not->toBe('quarterly');

    // Bez uprawnień do listy sezonu edytor ignoruje cudzy herb i pracuje na własnym.
    $stranger = User::factory()->create();
    $editor = Livewire::actingAs($stranger)->test('pages::settings.crest-editor', ['userId' => $player->id]);
    expect($editor->get('userId'))->toBeNull();
});

test('the crest is served as a square push icon and push messages use it', function () {
    $user = User::factory()->create();

    // Bez modułu: logo gry.
    Modules::set(Modules::CRESTS, false);
    $this->get(route('og.crest', $user))->assertRedirect();
    expect((new PushMessage('t', 'b', '/', 'tag'))->toWebPush($user, new PushMessage('t', 'b', '/', 'tag'))->toArray()['icon'])
        ->toBe('/images/lechtyper-logo.png');

    Modules::set(Modules::CRESTS, true);
    $response = $this->get(route('og.crest', $user))->assertOk()->assertHeader('Content-Type', 'image/png');
    expect(getimagesizefromstring((string) $response->getContent())[0])->toBe(192);

    $message = new PushMessage('t', 'b', '/', 'tag', [], [], 42);
    expect($message->toWebPush($user, $message)->toArray()['icon'])->toBe(route('og.crest', ['user' => 42], false));
});

test('every field pattern uses only shapes the png renderer understands', function () {
    foreach (Crest::DIVISIONS as $key => [, $svg]) {
        $stripped = preg_replace('/<(rect|polygon|path)\b[^>]*\/>/', '', $svg);
        expect($stripped)->toBe('', "division {$key}")
            ->and(str_contains($svg, '{p}'))->toBeFalse();
    }
    expect(Crest::DIVISIONS)->toHaveCount(107);
});
