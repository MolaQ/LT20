<?php

use App\Enums\MatchdayStatus;
use App\Enums\Permission;
use App\Enums\RoleName;
use App\Enums\SeasonStatus;
use App\Models\Automat;
use App\Models\Bot;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Friendly;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\Tip;
use App\Models\User;
use App\Notifications\FriendlyAssigned;
use App\Support\Automats;
use App\Support\Friendlies;
use App\Support\FriendlyPairing;
use App\Support\Modules;
use App\Support\PlayerCompetitions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// Sparingi: wyzwanie i przyjęcie, sparing zajmuje wolny typ rozgrywek (kto gra we wszystkich czterech, nie zagra),
// wynik liczony jak pojedynek ligowy i bilans.

function friendlyMatchday(): Matchday
{
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);

    return Matchday::create([
        'season_id' => $season->id,
        'number' => 1,
        'opponent' => 'Legia',
        'is_home' => true,
        'kickoff_at' => now()->addDay(),
        'status' => MatchdayStatus::Planned->value,
    ]);
}

/** Gracz w lidze sezonu i, opcjonalnie, w innych rozgrywkach (typy: cup, champions, legends). */
function friendlyPlayer(Matchday $matchday, int $position, array $types = []): User
{
    Role::findOrCreate(RoleName::User->value, 'web');
    $user = User::factory()->create(['team_name' => 'Drużyna '.$position]);
    $user->assignRole(RoleName::User->value);
    $team = SeasonTeam::create(['season_id' => $matchday->season_id, 'position' => $position, 'user_id' => $user->id]);
    foreach (['league', ...$types] as $type) {
        $competition = Competition::firstOrCreate(['season_id' => $matchday->season_id, 'type' => $type], ['name' => ucfirst($type), 'tier' => 1]);
        CompetitionEntry::create(['competition_id' => $competition->id, 'season_team_id' => $team->id, 'seed' => $position]);
    }

    return $user;
}

test('a challenge is a friendly at once and takes a free competition type', function () {
    $matchday = friendlyMatchday();
    $me = friendlyPlayer($matchday, 1);
    $rival = friendlyPlayer($matchday, 2, ['cup']);

    $friendly = Friendlies::challenge($me, $matchday, $rival);
    expect($friendly->challenger_set)->toBe('cup');

    expect($friendly->status)->toBe(Friendly::ACCEPTED)
        ->and($friendly->opponent_set)->toBe('champions')
        ->and(array_map(fn ($t) => $t->value, PlayerCompetitions::types($me->id, $matchday->season_id, 1)))->toBe(['league', 'cup'])
        ->and(array_map(fn ($t) => $t->value, PlayerCompetitions::types($rival->id, $matchday->season_id, 1)))->toBe(['league', 'cup', 'champions']);
});

test('a player in all four competition types cannot play a friendly', function () {
    $matchday = friendlyMatchday();
    $me = friendlyPlayer($matchday, 1);
    $busy = friendlyPlayer($matchday, 2, ['cup', 'champions', 'legends']);

    expect(Friendlies::blocker($busy, $matchday))->not->toBeNull()
        ->and(fn () => Friendlies::challenge($busy, $matchday))->toThrow(DomainException::class)
        ->and(fn () => Friendlies::challenge($me, $matchday, $busy))->toThrow(DomainException::class);
});

test('the same pair plays once per matchday and an open link goes to the first who accepts', function () {
    $matchday = friendlyMatchday();
    $me = friendlyPlayer($matchday, 1);
    $friend = friendlyPlayer($matchday, 2);
    $late = friendlyPlayer($matchday, 3);

    $link = Friendlies::challenge($me, $matchday);
    Friendlies::accept($link, $friend);

    expect($link->fresh()->opponent_id)->toBe($friend->id)
        ->and(fn () => Friendlies::accept($link->fresh(), $late))->toThrow(DomainException::class)
        ->and(fn () => Friendlies::challenge($me, $matchday, $friend))->toThrow(DomainException::class)
        ->and(fn () => Friendlies::challenge($friend, $matchday, $me))->toThrow(DomainException::class);
});

test('with friendlies a player has at most four matches in a matchday', function () {
    $matchday = friendlyMatchday();
    $me = friendlyPlayer($matchday, 1);
    $cupPlayer = friendlyPlayer($matchday, 2, ['cup']);
    $rivals = [friendlyPlayer($matchday, 3), friendlyPlayer($matchday, 4), friendlyPlayer($matchday, 5), friendlyPlayer($matchday, 6)];

    // Tylko liga: trzy sparingi, każdy w innym wolnym typie rozgrywek.
    foreach (array_slice($rivals, 0, 3) as $rival) {
        Friendlies::challenge($me, $matchday, $rival);
    }

    expect(Friendlies::openSets($me->id, $matchday))->toBe([])
        ->and(Friendlies::blocker($me, $matchday))->not->toBeNull()
        ->and(fn () => Friendlies::challenge($me, $matchday, $rivals[3]))->toThrow(DomainException::class)
        ->and(array_map(fn ($t) => $t->value, PlayerCompetitions::types($me->id, $matchday->season_id, 1)))->toBe(['league', 'cup', 'champions', 'legends'])
        ->and(Friendlies::openSets($cupPlayer->id, $matchday))->toBe(['champions', 'legends']);
});

test('an automat and a player in the friendly pool accept a challenge at once', function () {
    $matchday = friendlyMatchday();
    $me = friendlyPlayer($matchday, 1);
    $bot = friendlyPlayer($matchday, 2);
    $pool = friendlyPlayer($matchday, 3);
    Automat::create(['user_id' => $bot->id, 'tip_mode' => Automat::MODE_FIXED, 'tip_lech' => 1, 'tip_opponent' => 0, 'minutes_before' => 60, 'active' => true]);
    $pool->forceFill(['friendly_pool' => true])->save();

    expect(Friendlies::challenge($me, $matchday, $bot)->status)->toBe(Friendly::ACCEPTED)
        ->and(Friendlies::challenge($me, $matchday, $pool->fresh())->status)->toBe(Friendly::ACCEPTED);
});

test('automats are in the pool, pair up and fill every free slot of a pool player', function () {
    $matchday = friendlyMatchday();
    $automats = [];
    foreach ([1, 2, 3] as $position) {
        $automats[$position] = friendlyPlayer($matchday, $position);
        Automat::create(['user_id' => $automats[$position]->id, 'tip_mode' => Automat::MODE_FIXED, 'tip_lech' => 1, 'tip_opponent' => 0, 'minutes_before' => 60, 'active' => true]);
    }
    $human = friendlyPlayer($matchday, 4);

    // Gracz z puli: pewne miejsca, a przy wypełnianiu 3 godziny przed meczem (fallback) najpierw najlepszy automat.
    FriendlyPairing::join($human);
    expect(array_map(fn ($t) => $t->value, PlayerCompetitions::types($human->id, $matchday->season_id, 1)))->toBe(['league', 'cup', 'champions', 'legends']);
    FriendlyPairing::fill($matchday, true);
    // Automaty są w puli jak gracze (13.12.2026): każde wolne miejsce gracza dostaje rywala-automat.
    $rivals = Friendlies::activeFor($human->id, $matchday)->map(fn (Friendly $f) => $f->rivalOf($human->id)?->id)->sort()->values()->all();
    expect($rivals)->toBe(collect($automats)->pluck('id')->sort()->values()->all())
        ->and(Friendlies::openSets($human->id, $matchday))->toBe([])
        ->and($human->fresh()->friendly_pool)->toBeTrue()
        ->and($automats[1]->fresh()->friendly_pool)->toBeTrue();

    // Pary automatów: każdy gra z każdym najwyżej raz w kolejce, po kolei aż do limitu meczów.
    FriendlyPairing::automats($matchday);
    $pairs = Friendly::where('matchday_id', $matchday->id)->where('status', Friendly::ACCEPTED)->get()
        ->map(fn (Friendly $f) => collect([$f->challenger_id, $f->opponent_id])->sort()->implode('-'));

    expect($pairs->duplicates())->toBeEmpty()
        ->and(Friendlies::activeFor($automats[1]->id, $matchday)->count())->toBeLessThanOrEqual(3)
        ->and(Friendlies::activeFor($automats[3]->id, $matchday)->count())->toBeGreaterThanOrEqual(1);
});

test('the friendly is scored like a league duel and counts in the record', function () {
    $matchday = friendlyMatchday();
    $me = friendlyPlayer($matchday, 1);
    $rival = friendlyPlayer($matchday, 2);
    $friendly = Friendlies::challenge($me, $matchday, $rival);
    $friendly->refresh();

    $matchday->update(['lech_goals' => 2, 'opponent_goals' => 1]);
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => $me->id, 'lech_goals' => 2, 'opponent_goals' => 1, 'saved_at' => now()]);
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => $rival->id, 'lech_goals' => 0, 'opponent_goals' => 3, 'saved_at' => now()]);

    Friendlies::settle($matchday->fresh(), [], Tip::where('matchday_id', $matchday->id)->get()->keyBy('user_id'));
    $friendly->refresh();

    expect($friendly->isSettled())->toBeTrue()
        ->and($friendly->scoreFor($me->id)[0])->toBeGreaterThan($friendly->scoreFor($me->id)[1])
        ->and(Friendlies::record($me->id))->toBe(['played' => 1, 'won' => 1, 'drawn' => 0, 'lost' => 0])
        ->and(Friendlies::record($rival->id))->toBe(['played' => 1, 'won' => 0, 'drawn' => 0, 'lost' => 1]);
});

test('the friendlies page challenges a team found by name', function () {
    $matchday = friendlyMatchday();
    $me = friendlyPlayer($matchday, 1);
    $rival = friendlyPlayer($matchday, 2);

    Livewire::actingAs($me)->test('pages::friendlies')
        ->set('search', 'Drużyna 2')
        ->assertSee('Drużyna 2')
        ->call('challenge', $rival->id);

    expect(Friendly::where('challenger_id', $me->id)->where('opponent_id', $rival->id)->exists())->toBeTrue();
});

test('the invite link remembers the token for a guest', function () {
    $matchday = friendlyMatchday();
    $me = friendlyPlayer($matchday, 1);
    $friendly = Friendlies::challenge($me, $matchday);

    $this->get(route('friendly.invite', $friendly->token))->assertOk()->assertSee('Drużyna 1');
    expect(session('friendly_token'))->toBe($friendly->token);
});

test('a played friendly can be shown off as a story graphic', function () {
    $matchday = friendlyMatchday();
    $me = friendlyPlayer($matchday, 1);
    $rival = friendlyPlayer($matchday, 2);
    $friendly = Friendlies::challenge($me, $matchday, $rival);
    $friendly->refresh()->update(['challenger_goals' => 3, 'opponent_goals' => 1, 'settled_at' => now()]);

    Livewire::actingAs($me)->test('pages::friendlies')
        ->call('showStory', $friendly->id)
        ->assertSet('story', $friendly->id)
        ->assertDispatched('ui-sheet')
        ->assertSee('Drużyna 2');
});

test('the season ranking gives 3 points for a win and 1 for a draw', function () {
    $matchday = friendlyMatchday();
    $ada = friendlyPlayer($matchday, 1);
    $bob = friendlyPlayer($matchday, 2);
    $cid = friendlyPlayer($matchday, 3);
    foreach ([[$ada, $bob, 2, 0], [$cid, $bob, 1, 1]] as [$home, $away, $h, $a]) {
        Friendly::create(['matchday_id' => $matchday->id, 'challenger_id' => $home->id, 'opponent_id' => $away->id, 'token' => Str::random(32),
            'challenger_set' => 'cup', 'opponent_set' => 'cup', 'status' => Friendly::ACCEPTED, 'challenger_goals' => $h, 'opponent_goals' => $a, 'settled_at' => now()]);
    }

    $ranking = Friendlies::ranking($matchday->season_id);

    expect(array_map(fn ($row) => [$row['user']->id, $row['points']], $ranking))->toBe([[$ada->id, 3], [$cid->id, 1], [$bob->id, 1]]);
});

test('turned off friendlies disappear and are not scored, then come back', function () {
    $matchday = friendlyMatchday();
    $me = friendlyPlayer($matchday, 1);
    $rival = friendlyPlayer($matchday, 2);
    $friendly = Friendlies::challenge($me, $matchday, $rival);

    Modules::set(Modules::FRIENDLIES, false);

    expect(array_map(fn ($t) => $t->value, PlayerCompetitions::types($me->id, $matchday->season_id, 1)))->toBe(['league'])
        ->and(Friendlies::matchesOf($matchday))->toBe([])
        ->and(fn () => Friendlies::challenge($me, $matchday))->toThrow(DomainException::class);
    $this->actingAs($me)->get(route('friendlies'))->assertNotFound();

    Modules::set(Modules::FRIENDLIES, true);

    expect(array_map(fn ($t) => $t->value, PlayerCompetitions::types($me->id, $matchday->season_id, 1)))->toBe(['league', 'cup']);
});

test('the admin turns modules on and off in the panel', function () {
    Spatie\Permission\Models\Permission::findOrCreate(Permission::DashboardAccess->value, 'web');
    Spatie\Permission\Models\Permission::findOrCreate(Permission::SeasonList->value, 'web');
    Spatie\Permission\Models\Permission::findOrCreate(Permission::SeasonEdit->value, 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo([Permission::DashboardAccess->value, Permission::SeasonList->value, Permission::SeasonEdit->value]);

    Livewire::actingAs($admin)->test('pages::dashboard.modules')->set('enabled.friendlies', false);

    expect(Friendlies::on())->toBeFalse();
});

test('a pool player without a rival plays the best free bot three hours before kick-off', function () {
    $matchday = friendlyMatchday();
    $matchday->update(['kickoff_at' => now()->addHours(2)]);
    $human = friendlyPlayer($matchday, 1);
    $bot = Bot::create(['sort_order' => 1, 'name' => 'Bot FC', 'is_active' => true]);
    SeasonTeam::create(['season_id' => $matchday->season_id, 'position' => 2, 'bot_id' => $bot->id]);
    $human->forceFill(['friendly_pool' => true])->save();

    FriendlyPairing::run();
    $friendly = Friendly::where('challenger_id', $human->id)->first();

    expect($friendly?->opponent_bot_id)->toBe($bot->id)
        ->and($friendly?->status)->toBe(Friendly::ACCEPTED)
        ->and($friendly?->opponent_set)->toBe('league')
        ->and(Friendlies::botSets($matchday))->toBe([$bot->id => ['league']])
        ->and(Friendlies::label($friendly, $human->id))->toContain('Bot FC');
});

test('the friendlies page lists teams with free slots and the pool, and a pool player gets a push and an email', function () {
    Notification::fake();
    $matchday = friendlyMatchday();
    $me = friendlyPlayer($matchday, 1);
    $free = friendlyPlayer($matchday, 2);
    $busy = friendlyPlayer($matchday, 3, ['cup', 'champions', 'legends']);
    $pool = friendlyPlayer($matchday, 4);
    $pool->forceFill(['friendly_pool' => true, 'email_reminder_hours' => 24])->save();

    $available = collect(Friendlies::available($matchday, $me->id))->mapWithKeys(fn ($row) => [$row['user']->id => [$row['slots'], $row['auto']]]);
    expect($available->all())->toBe([$free->id => [3, false], $pool->id => [3, true]])
        ->and($available->has($busy->id))->toBeFalse();

    Livewire::actingAs($me)->test('pages::friendlies')
        ->assertSee(__('Point at a rival'))
        ->assertSee('Drużyna 4');

    Friendlies::challenge($me, $matchday, $pool->fresh());
    Notification::assertSentTo($pool, FriendlyAssigned::class);
});

test('pool players pair up with people first and bots wait until three hours before kick-off', function () {
    $matchday = friendlyMatchday();
    $first = friendlyPlayer($matchday, 1);
    $second = friendlyPlayer($matchday, 2);
    $automat = friendlyPlayer($matchday, 3);
    Automat::create(['user_id' => $automat->id, 'tip_mode' => Automat::MODE_FIXED, 'tip_lech' => 1, 'tip_opponent' => 0, 'minutes_before' => 60, 'active' => true]);
    $bot = Bot::create(['sort_order' => 1, 'name' => 'Bot FC', 'is_active' => true]);
    SeasonTeam::create(['season_id' => $matchday->season_id, 'position' => 4, 'bot_id' => $bot->id]);
    foreach ([$first, $second, $automat] as $user) {
        $user->forceFill(['friendly_pool' => true])->save();
    }

    // Sparing z botem przydzielony za wcześnie: odwołany, a jego miejsce dostaje człowiek.
    $early = FriendlyPairing::withBot($first, $matchday);
    FriendlyPairing::run();

    $rivals = fn (User $user) => Friendlies::activeFor($user->id, $matchday)->map(fn (Friendly $f) => $f->rivalOf($user->id)?->id)->values()->all();
    expect($early->fresh()->status)->toBe(Friendly::CANCELLED)
        ->and($rivals($first))->toBe([$second->id])
        ->and(Friendly::where('matchday_id', $matchday->id)->whereNotNull('opponent_bot_id')->where('status', Friendly::ACCEPTED)->exists())->toBeFalse()
        ->and(Friendlies::activeFor($automat->id, $matchday)->count())->toBe(0);

    // 3 godziny przed meczem: wolne miejsca dostają automat, a dopiero potem bota.
    $this->travelTo($matchday->kickoff_at->copy()->subHours(2));
    FriendlyPairing::run();

    expect(collect($rivals($first))->contains($automat->id))->toBeTrue()
        ->and(Friendlies::openSets($first->id, $matchday))->toBe([]);
});

test('an automat sends its players to the friendlies from the strongest rival', function () {
    $matchday = friendlyMatchday();
    $strong = friendlyPlayer($matchday, 1);
    $automatUser = friendlyPlayer($matchday, 3);
    $weak = friendlyPlayer($matchday, 5);
    Automat::create(['user_id' => $automatUser->id, 'tip_mode' => Automat::MODE_FIXED, 'tip_lech' => 1, 'tip_opponent' => 0, 'minutes_before' => 60, 'active' => true]);
    $strong->forceFill(['friendly_pool' => true])->save();
    $weak->forceFill(['friendly_pool' => true])->save();

    // Najpierw sparing ze słabszym (pierwszy wolny typ), potem z silniejszym.
    $first = Friendlies::challenge($automatUser->fresh(), $matchday, $weak->fresh());
    $second = Friendlies::challenge($automatUser->fresh(), $matchday, $strong->fresh());
    $sets = Friendlies::setsInRound($automatUser->id, $matchday->season_id, $matchday->number);

    expect(array_keys(Automats::friendlyRivals($automatUser, $matchday, $sets)))
        ->toBe([$second->setFor($automatUser->id), $first->setFor($automatUser->id)]);
});
