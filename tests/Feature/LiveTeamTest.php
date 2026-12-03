<?php

use App\Enums\MatchdayStatus;
use App\Enums\RoleName;
use App\Enums\SeasonStatus;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\QuestionAnswer;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\TeamScore;
use App\Models\Tip;
use App\Models\User;
use App\Support\LiveTeam;
use Spatie\Permission\Models\Role;

// „Moja drużyna gra”: link w menu Więcej i strona z pojedynkami zespołu na żywo oraz po przeliczeniu kolejki.

/** @return array{0: Matchday, 1: User, 2: User, 3: Fixture} */
function liveTeamSetup(MatchdayStatus $status = MatchdayStatus::Planned): array
{
    Role::findOrCreate(RoleName::User->value, 'web');
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $matchday = Matchday::create([
        'season_id' => $season->id, 'number' => 1, 'opponent' => 'GKS Katowice', 'is_home' => true,
        'kickoff_at' => now()->subHour(), 'status' => $status->value,
    ]);
    $matchday->forceFill(['lech_goals' => 2, 'opponent_goals' => 1])->save();
    $league = Competition::create(['season_id' => $season->id, 'type' => 'league', 'tier' => 1, 'name' => 'Ekstraklasa']);
    $entries = [];
    $users = [];
    foreach (['Kolejorz Kaczory', 'Pyra KKS'] as $i => $name) {
        $user = User::factory()->create(['team_name' => $name]);
        $user->assignRole(RoleName::User->value);
        $team = SeasonTeam::create(['season_id' => $season->id, 'position' => $i + 1, 'user_id' => $user->id]);
        $entries[] = CompetitionEntry::create(['competition_id' => $league->id, 'season_team_id' => $team->id, 'seed' => $i + 1]);
        $users[] = $user;
    }
    $fixture = Fixture::create(['competition_id' => $league->id, 'round' => 1, 'home_entry_id' => $entries[0]->id, 'away_entry_id' => $entries[1]->id]);

    return [$matchday, $users[0], $users[1], $fixture];
}

test('the more menu links to the live team page during the match and to recent games after it', function () {
    [$matchday, $me] = liveTeamSetup();

    expect(LiveTeam::link($me))->toMatchArray(['label' => __(':team is playing', ['team' => 'Kolejorz Kaczory']), 'live' => true])
        ->and(LiveTeam::link(null))->toBeNull();

    $matchday->update(['status' => MatchdayStatus::Played->value]);

    expect(LiveTeam::link($me))->toMatchArray(['label' => __(':team: recent games', ['team' => 'Kolejorz Kaczory']), 'live' => false]);
});

test('the live page shows the duel with my team on the left, the tip hits and every question', function () {
    [$matchday, $me, $rival, $fixture] = liveTeamSetup();
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => $me->id, 'lech_goals' => 2, 'opponent_goals' => 1, 'saved_at' => now()]);
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => $rival->id, 'lech_goals' => 0, 'opponent_goals' => 1, 'saved_at' => now()]);
    $hit = MatchdayQuestion::create(['matchday_id' => $matchday->id, 'score_set' => 'league', 'position' => 1, 'text' => 'Czy Lech strzeli gola?', 'correct' => true]);
    $open = MatchdayQuestion::create(['matchday_id' => $matchday->id, 'score_set' => 'league', 'position' => 2, 'text' => 'Czy będzie czerwona kartka?']);
    $miss = MatchdayQuestion::create(['matchday_id' => $matchday->id, 'score_set' => 'league', 'position' => 3, 'text' => 'Czy rywal nie strzeli?', 'correct' => false]);
    QuestionAnswer::create(['matchday_question_id' => $hit->id, 'user_id' => $me->id, 'score_set' => 'league', 'answer' => true, 'side' => 'attack']);
    QuestionAnswer::create(['matchday_question_id' => $open->id, 'user_id' => $me->id, 'score_set' => 'league', 'answer' => false, 'side' => 'attack']);
    QuestionAnswer::create(['matchday_question_id' => $miss->id, 'user_id' => $me->id, 'score_set' => 'league', 'answer' => true, 'side' => 'defense']);

    // Rywal jest gospodarzem: strona i tak ustawia mój zespół po lewej.
    $fixture->update(['home_entry_id' => $fixture->away_entry_id, 'away_entry_id' => $fixture->home_entry_id]);

    $view = LiveTeam::view($me);
    $panel = $view['panels'][0];
    expect($view['live'])->toBeTrue()
        ->and($panel['home']['name'])->toBe('Kolejorz Kaczory')
        ->and($panel['home']['tip_hits']['points'])->toBe(3)
        ->and(array_column($panel['home']['questions']['attack'], 'status'))->toBe(['hit', 'open'])
        ->and(array_column($panel['home']['questions']['defense'], 'status'))->toBe(['miss']);

    $this->actingAs($me)->get(route('my-live'))
        ->assertOk()
        ->assertSee('Kolejorz Kaczory')
        ->assertSee('Pyra KKS')
        ->assertSee('Czy będzie czerwona kartka?')
        ->assertSee(__('Where the goals come from'))
        ->assertSee(__('A miss: these questions give 0, whatever the other answers.'))
        ->assertSee(__('waiting: +1 if hit'));
});

test('after the matchday the page shows the final result from the saved scores', function () {
    [$matchday, $me, $rival, $fixture] = liveTeamSetup(MatchdayStatus::Played);
    $fixture->update(['home_goals' => 4, 'away_goals' => 1, 'winner_entry_id' => $fixture->home_entry_id]);
    foreach ([[$me, 4, 2, 1], [$rival, 1, 0, 0]] as [$user, $offense, $tip, $defense]) {
        TeamScore::create([
            'matchday_id' => $matchday->id, 'season_team_id' => SeasonTeam::where('user_id', $user->id)->value('id'), 'user_id' => $user->id,
            'score_set' => 'league', 'has_tip' => true, 'tip_lech' => 2, 'tip_opponent' => 1, 'tipped_at' => now(), 'tip_points' => $tip,
            'outcome_hit' => true, 'diff_hit' => true, 'exact_hit' => false, 'offense_bonus' => $offense - $tip, 'defense_bonus' => $defense,
            'question_offense' => 0, 'question_defense' => $defense, 'offense' => $offense, 'own_goals' => 0, 'experience' => 0,
            'yellow_cards' => 0, 'red_cards' => 0,
        ]);
    }

    $panel = LiveTeam::view($me)['panels'][0];
    expect($panel['fixture']['home']['now'])->toBe(4)
        ->and($panel['fixture']['winner'])->toBe('home')
        ->and($panel['home']['numbers']['attack']['now'])->toBe(4);

    $this->actingAs($me)->get(route('my-live'))
        ->assertOk()
        ->assertSee(__(':team: recent games', ['team' => 'Kolejorz Kaczory']))
        ->assertSee(__('won'));
});

test('any duel has its own live page, with the viewer\'s team on the left', function () {
    [$matchday, $me, $rival, $fixture] = liveTeamSetup();
    Tip::create(['matchday_id' => $matchday->id, 'user_id' => $me->id, 'lech_goals' => 2, 'opponent_goals' => 0, 'saved_at' => now()]);

    $this->get(route('live-duel', $fixture))
        ->assertOk()
        ->assertSee('Kolejorz Kaczory – Pyra KKS');

    $view = LiveTeam::fixtureView($fixture, $rival);
    expect($view['panel']['home']['name'])->toBe('Pyra KKS')
        ->and($view['panel']['odds']['win'] + $view['panel']['odds']['draw'] + $view['panel']['odds']['loss'])->toBe(100);
});
