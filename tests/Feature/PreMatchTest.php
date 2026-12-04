<?php

use App\Enums\MatchdayStatus;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\Tip;
use App\Models\User;
use App\Support\Guide;
use App\Support\PreMatch;

// Szanse przed pierwszym gwizdkiem: własna strona z tego, co ustawiła, rywal zawsze ze średnich.

/** @return array{0: Matchday, 1: User, 2: User} */
function preMatchSetup(): array
{
    [$played, $me, $rival, $fixture] = liveTeamSetup(MatchdayStatus::Played);
    // Kolejka 1: ja 2 za typ, 2 z zawodników, 1 z pytań obrony; rywal 0 za typ i 1 z zawodników.
    foreach ([[$me, 2, 2, 0, 1], [$rival, 0, 1, 0, 0]] as [$user, $tip, $players, $clean, $qd]) {
        TeamScore::create([
            'matchday_id' => $played->id, 'season_team_id' => SeasonTeam::where('user_id', $user->id)->value('id'), 'user_id' => $user->id,
            'score_set' => 'league', 'has_tip' => true, 'tip_lech' => 2, 'tip_opponent' => 1, 'tipped_at' => now(), 'tip_points' => $tip,
            'outcome_hit' => true, 'diff_hit' => true, 'exact_hit' => false, 'offense_bonus' => $players, 'defense_bonus' => $clean + $qd,
            'question_offense' => 0, 'question_defense' => $qd, 'offense' => $tip + $players, 'own_goals' => 0, 'experience' => 0,
            'yellow_cards' => 0, 'red_cards' => 0,
        ]);
    }
    $next = Matchday::create(['season_id' => $played->season_id, 'number' => 2, 'opponent' => 'Legia', 'is_home' => false,
        'kickoff_at' => now()->addDay(), 'status' => MatchdayStatus::Planned->value]);
    Fixture::create(['competition_id' => $fixture->competition_id, 'round' => 2, 'home_entry_id' => $fixture->away_entry_id, 'away_entry_id' => $fixture->home_entry_id]);

    return [$next, $me, $rival];
}

test('before kick-off my side counts from what I set and the rival from averages', function () {
    [$next, $me, $rival] = preMatchSetup();
    $panel = fn () => PreMatch::panels($next, SeasonTeam::where('user_id', $me->id)->firstOrFail())[0];

    // Bez typu: średnia 2 + skład 6 × 0,75 + 2 + pytania 1 = 9,5; rywal 0 + 4,5 + 1 + 0 = 5,5.
    expect($panel()['mine'])->toMatchArray(['name' => 'Kolejorz Kaczory', 'tip' => 2.0, 'squad' => 6.5, 'questions' => 1.0, 'total' => 9.5])
        ->and($panel()['rival']['total'])->toBe(5.5)
        ->and($panel()['odds'])->toBe(['win' => 63, 'loss' => 37]);

    // Typ wysłany: pełne 3. Typ rywala jest tajny i nic u niego nie zmienia.
    Tip::create(['matchday_id' => $next->id, 'user_id' => $me->id, 'lech_goals' => 1, 'opponent_goals' => 1, 'saved_at' => now()]);
    Tip::create(['matchday_id' => $next->id, 'user_id' => $rival->id, 'lech_goals' => 3, 'opponent_goals' => 0, 'saved_at' => now()]);
    expect($panel()['mine']['tip'])->toBe(3.0)
        ->and($panel()['rival'])->toMatchArray(['tip' => 0.0, 'tip_sent' => false, 'total' => 5.5])
        ->and($panel()['odds']['win'])->toBe(66);

    Fixture::where('round', 1)->update(['home_goals' => 4, 'away_goals' => 1]);
    $this->actingAs($me)->get(route('my-live'))
        ->assertOk()
        // Strona „Na żywo” nie pokazuje szans przed meczem, tylko wyniki ostatniej kolejki.
        ->assertDontSee(__('Chances of :team to win', ['team' => 'Kolejorz Kaczory']))
        // Ostatnia kolejka: same wyniki z odnośnikiem do okna meczu, bez pełnej rozpiski.
        ->assertSee(route('live-duel', ['fixture' => Fixture::where('round', 1)->value('id')]), false)
        ->assertSee('4:1')
        ->assertDontSee(__('Full breakdown'));
});

test('a team without a game in the competition counts with the averages of all teams', function () {
    [$next, $me] = preMatchSetup();
    $team = SeasonTeam::create(['season_id' => $next->season_id, 'position' => 3, 'user_id' => User::factory()->create()->id]);

    expect(PreMatch::averages($next, $team, 'league'))->toMatchArray(['tip' => 1.0, 'squad' => 1.5, 'questions' => 2.5, 'new' => true]);
});

test('the rules do not explain how the chances are counted', function () {
    expect(array_column(Guide::rules(), 0))->not->toContain(__('Chances to win'));
});

test('the duel window shows the chances before kick-off, from averages for someone outside the duel', function () {
    [$next, $me, $rival] = preMatchSetup();
    Tip::create(['matchday_id' => $next->id, 'user_id' => $me->id, 'lech_goals' => 1, 'opponent_goals' => 1, 'saved_at' => now()]);
    $fixture = Fixture::where('round', 2)->firstOrFail();

    // Mój zespół gra na wyjeździe, ale w oknie jest po lewej i liczy się z wysłanym typem.
    $mine = PreMatch::fixture($next, $fixture, SeasonTeam::where('user_id', $me->id)->first());
    expect($mine)->toMatchArray(['own' => true])->and($mine['mine']['tip'])->toBe(3.0);

    // Ktoś spoza pojedynku: obie strony ze średnich, gospodarz po lewej.
    $outside = PreMatch::fixture($next, $fixture, null);
    expect($outside['own'])->toBeFalse()
        ->and($outside['mine']['name'])->toBe('Pyra KKS')
        ->and($outside['rival']['tip'])->toBe(2.0);
});
