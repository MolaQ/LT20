<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\PrivateLeague;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\User;
use App\Support\PrivateLeagues;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.url' => 'http://localhost']);
    URL::forceRootUrl('http://localhost');
});

function privateLeagueSeason(): Season
{
    return Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
}

test('a player creates a private league and friends join it by invitation', function () {
    $season = privateLeagueSeason();
    $owner = User::factory()->create();
    $friend = User::factory()->create();

    $league = PrivateLeagues::create($owner, 'Kolejorze z osiedla');
    PrivateLeagues::join($league, $friend);

    expect($league->season_id)->toBe($season->id)
        ->and($league->members()->pluck('users.id')->all())->toBe([$owner->id, $friend->id])
        ->and($league->invite_code)->toHaveLength(8);
});

test('private league ranking counts one tip score per matchday', function () {
    $season = privateLeagueSeason();
    $owner = User::factory()->create(['team_name' => 'Kolejorz A']);
    $friend = User::factory()->create(['team_name' => 'Kolejorz B']);
    $league = PrivateLeagues::create($owner, 'Znajomi');
    PrivateLeagues::join($league, $friend);

    $matchday = Matchday::create([
        'season_id' => $season->id,
        'number' => 1,
        'opponent' => 'Legia',
        'kickoff_at' => now()->subDay(),
        'status' => MatchdayStatus::Played->value,
        'lech_goals' => 2,
        'opponent_goals' => 1,
    ]);
    $ownerTeam = SeasonTeam::create(['season_id' => $season->id, 'position' => 1, 'user_id' => $owner->id]);
    $friendTeam = SeasonTeam::create(['season_id' => $season->id, 'position' => 2, 'user_id' => $friend->id]);

    foreach (['league', 'cup'] as $set) {
        TeamScore::create([
            'matchday_id' => $matchday->id,
            'season_team_id' => $ownerTeam->id,
            'user_id' => $owner->id,
            'score_set' => $set,
            'has_tip' => true,
            'tip_points' => 3,
            'outcome_hit' => true,
            'diff_hit' => true,
            'exact_hit' => true,
        ]);
    }
    TeamScore::create([
        'matchday_id' => $matchday->id,
        'season_team_id' => $friendTeam->id,
        'user_id' => $friend->id,
        'score_set' => 'league',
        'has_tip' => true,
        'tip_points' => 1,
        'outcome_hit' => true,
    ]);
    $emptyMatchday = Matchday::create(['season_id' => $season->id, 'number' => 2, 'status' => MatchdayStatus::Played->value]);
    TeamScore::create([
        'matchday_id' => $emptyMatchday->id,
        'season_team_id' => $ownerTeam->id,
        'user_id' => $owner->id,
        'score_set' => 'league',
        'has_tip' => false,
        'tip_points' => 0,
    ]);

    $ranking = PrivateLeagues::ranking($league);

    expect($ranking[0])->toMatchArray(['place' => 1, 'points' => 3, 'tips' => 1, 'exact' => 1])
        ->and($ranking[0]['user']->is($owner))->toBeTrue()
        ->and($ranking[1])->toMatchArray(['place' => 2, 'points' => 1, 'tips' => 1]);
});

test('membership and creation limits are enforced', function () {
    $season = privateLeagueSeason();
    $owner = User::factory()->create();

    PrivateLeagues::create($owner, 'Pierwsza');
    expect(fn () => PrivateLeagues::create($owner, 'Druga'))->toThrow(DomainException::class);

    $member = User::factory()->create();
    foreach (range(1, PrivateLeague::MAX_MEMBERSHIPS) as $index) {
        $anotherOwner = User::factory()->create();
        $anotherSeasonLeague = PrivateLeague::create([
            'season_id' => $season->id,
            'owner_id' => $anotherOwner->id,
            'name' => 'Liga '.$index,
            'invite_code' => 'LIGA'.str_pad((string) $index, 4, '0', STR_PAD_LEFT),
        ]);
        $anotherSeasonLeague->members()->attach($member->id, ['joined_at' => now()]);
    }

    $league = PrivateLeague::where('owner_id', $owner->id)->firstOrFail();
    expect(fn () => PrivateLeagues::join($league, $member))->toThrow(DomainException::class);
});

test('only the owner can remove another member', function () {
    privateLeagueSeason();
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $outsider = User::factory()->create();
    $league = PrivateLeagues::create($owner, 'Znajomi');
    PrivateLeagues::join($league, $member);

    expect(fn () => PrivateLeagues::remove($league, $outsider, $member))->toThrow(DomainException::class);

    PrivateLeagues::remove($league, $owner, $member);
    expect($league->members()->whereKey($member->id)->exists())->toBeFalse();
});

test('a verified player creates and joins leagues through the Livewire page', function () {
    privateLeagueSeason();
    $owner = User::factory()->create();
    $friend = User::factory()->create();

    Livewire::actingAs($owner)->test('pages::private-leagues')
        ->set('name', 'Kolejorze z pracy')
        ->call('create')
        ->assertSee('Kolejorze z pracy');

    $league = PrivateLeague::firstOrFail();
    Livewire::actingAs($friend)->test('pages::private-leagues')
        ->set('joinCode', $league->invite_code)
        ->call('join')
        ->assertSee('Kolejorze z pracy');

    expect($league->members()->whereKey($friend->id)->exists())->toBeTrue();
});

test('a guest invitation survives login and a signed in friend can accept it', function () {
    privateLeagueSeason();
    $owner = User::factory()->create();
    $friend = User::factory()->create();
    $league = PrivateLeagues::create($owner, 'Rodzina Kibica');

    $this->get(route('private-leagues.invite', $league->invite_code))
        ->assertOk()
        ->assertSee('Rodzina Kibica');
    expect(session('private_league_code'))->toBe($league->invite_code)
        ->and(session('url.intended'))->toBe(route('private-leagues.invite', $league->invite_code));

    Livewire::actingAs($friend)->test('pages::private-league-invite', ['code' => $league->invite_code])
        ->call('join')
        ->assertRedirect(route('private-leagues'));

    expect($league->members()->whereKey($friend->id)->exists())->toBeTrue()
        ->and(session('private_league_code'))->toBeNull();
});

test('private leagues require an authenticated verified player', function () {
    $this->get(route('private-leagues'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->unverified()->create())
        ->get(route('private-leagues'))
        ->assertRedirect(route('verification.notice'));
});

test('logging in after opening a private league invitation returns to that invitation', function () {
    privateLeagueSeason();
    $owner = User::factory()->create();
    $friend = User::factory()->create();
    $league = PrivateLeagues::create($owner, 'Paczka z pracy');

    $this->get(route('private-leagues.invite', $league->invite_code))->assertOk();

    $this->post(route('login.store'), ['email' => $friend->email, 'password' => 'password'])
        ->assertRedirect(route('private-leagues.invite', $league->invite_code));
});

test('an unverified player is sent to verification before joining a private league', function () {
    privateLeagueSeason();
    $owner = User::factory()->create();
    $friend = User::factory()->unverified()->create();
    $league = PrivateLeagues::create($owner, 'Paczka z pracy');

    Livewire::actingAs($friend)->test('pages::private-league-invite', ['code' => $league->invite_code])
        ->call('join')
        ->assertRedirect(route('verification.notice'));

    expect($league->members()->whereKey($friend->id)->exists())->toBeFalse();
});
