<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\PrivateLeague;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\User;
use App\Support\Modules;
use App\Support\PrivateLeagues;
use Livewire\Livewire;

// Prywatne ligi znajomych (25.12.2026): moduł na start wyłączony, zakładanie, zaproszenie linkiem, tabela z punktów gry.

test('private leagues are off by default and their pages are not found', function () {
    $user = User::factory()->create();

    expect(Modules::enabled(Modules::PRIVATE_LEAGUES))->toBeFalse();
    $this->actingAs($user)->get(route('leagues'))->assertNotFound();
    $this->get(route('leagues.invite', ['code' => 'ABCD2345']))->assertNotFound();
});

test('a player founds a league, a friend joins with the link and the table sums the game points', function () {
    Modules::set(Modules::PRIVATE_LEAGUES, true);
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $owner = User::factory()->create(['team_name' => 'Biuro FC', 'premium_until' => now()->addMonth()]);
    $friend = User::factory()->create(['team_name' => 'Kumple z osiedla']);
    $stranger = User::factory()->create(['team_name' => 'Obcy']);

    $league = PrivateLeagues::create($owner, '  Liga   z biura ');
    // Bez premium nie można założyć ligi, ale można do niej dołączyć.
    expect(fn () => PrivateLeagues::create($friend, 'Moja liga'))->toThrow(DomainException::class);
    expect($league->name)->toBe('Liga z biura')
        ->and($league->hasMember($owner->id))->toBeTrue()
        ->and(strlen($league->code))->toBe(8);

    // Gość z linkiem widzi zaproszenie, a po zalogowaniu dołącza.
    $this->get($league->inviteUrl())->assertOk()->assertSee('Liga z biura');
    Livewire::actingAs($friend)->test('pages::league-invite', ['code' => strtolower($league->code)])
        ->call('join')
        ->assertRedirect(route('leagues.show', $league));
    expect($league->hasMember($friend->id))->toBeTrue();

    foreach ([1 => [[$owner, 3, 2, true], [$friend, 1, 0, false]], 2 => [[$owner, 0, 0, false], [$friend, 3, 4, true]]] as $number => $scores) {
        $matchday = Matchday::create(['season_id' => $season->id, 'number' => $number, 'opponent' => 'Rywal '.$number, 'is_home' => true,
            'kickoff_at' => now()->subWeeks(3 - $number), 'status' => MatchdayStatus::Played->value, 'lech_goals' => 2, 'opponent_goals' => 1]);
        foreach ($scores as $i => [$user, $points, $bonus, $exact]) {
            $team = SeasonTeam::firstOrCreate(['season_id' => $season->id, 'user_id' => $user->id], ['position' => $i + 1]);
            TeamScore::create(['matchday_id' => $matchday->id, 'season_team_id' => $team->id, 'user_id' => $user->id, 'score_set' => 'league',
                'has_tip' => true, 'tip_points' => $points, 'exact_hit' => $exact, 'offense_bonus' => $bonus]);
        }
    }
    $strangerTeam = SeasonTeam::create(['season_id' => $season->id, 'position' => 3, 'user_id' => $stranger->id]);
    TeamScore::create(['matchday_id' => Matchday::first()->id, 'season_team_id' => $strangerTeam->id, 'user_id' => $stranger->id,
        'score_set' => 'league', 'has_tip' => true, 'tip_points' => 3, 'offense_bonus' => 9]);

    $table = PrivateLeagues::table($league->fresh(), $season);

    expect(array_map(fn ($row) => $row['user']->id, $table))->toBe([$friend->id, $owner->id])
        ->and($table[0]['points'])->toBe(8)
        ->and($table[0]['last'])->toBe(7)
        ->and($table[1]['points'])->toBe(5)
        ->and($table[1]['exact'])->toBe(1);

    Livewire::actingAs($friend)->test('pages::league', ['league' => (string) $league->id])
        ->assertSee('Kumple z osiedla')
        ->assertDontSee('Obcy');

    // Kto nie należy do ligi, nie widzi jej tabeli.
    $this->actingAs($stranger)->get(route('leagues.show', $league))->assertNotFound();
});

test('only the founder manages the league and leaving hands it over', function () {
    Modules::set(Modules::PRIVATE_LEAGUES, true);
    $owner = User::factory()->create(['premium_until' => now()->addMonth()]);
    $friend = User::factory()->create();
    $league = PrivateLeagues::create($owner, 'Fanklub');
    PrivateLeagues::join($friend, $league);
    $oldCode = $league->code;

    expect(fn () => PrivateLeagues::remove($friend, $league, $owner->id))->toThrow(DomainException::class)
        ->and(fn () => PrivateLeagues::join($friend, $league))->toThrow(DomainException::class);

    PrivateLeagues::newInvite($owner, $league);
    expect($league->fresh()->code)->not->toBe($oldCode)
        ->and(PrivateLeagues::findByCode($oldCode))->toBeNull();

    PrivateLeagues::leave($owner, $league->fresh());
    expect($league->fresh()->owner_id)->toBe($friend->id);

    PrivateLeagues::leave($friend, $league->fresh());
    expect(PrivateLeague::find($league->id))->toBeNull();
});
