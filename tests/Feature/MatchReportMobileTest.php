<?php

use App\Enums\MatchdayStatus;
use App\Enums\Permission;
use App\Enums\PlayerStatus;
use App\Enums\SeasonStatus;
use App\Models\LechMatch;
use App\Models\LechPlayer;
use App\Models\MatchAppearance;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\QuestionTemplate;
use App\Models\Season;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;

// Protokół meczu na telefon: skład z poprzedniego meczu i zakładki pod wynikiem.

function reportAdmin(): User
{
    PermissionModel::findOrCreate(Permission::SeasonEdit->value, 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo(Permission::SeasonEdit->value);

    return $admin;
}

test('an empty line-up can be copied from the previous match without excluded players', function () {
    $previous = LechMatch::create(['opponent' => 'Legia', 'kickoff_at' => now()->subWeek()]);
    $match = LechMatch::create(['opponent' => 'Wisła', 'kickoff_at' => now()->subDay()]);
    $keeper = LechPlayer::create(['name' => 'Bartosz Mrozek', 'number' => 1, 'position' => 'goalkeeper']);
    $striker = LechPlayer::create(['name' => 'Mikael Ishak', 'number' => 9, 'position' => 'forward']);
    $gone = LechPlayer::create(['name' => 'Ktoś Odszedł', 'number' => 77, 'position' => 'forward']);
    MatchAppearance::create(['lech_match_id' => $previous->id, 'lech_player_id' => $keeper->id, 'started' => true, 'on_slot' => 0, 'off_slot' => 4]);
    MatchAppearance::create(['lech_match_id' => $previous->id, 'lech_player_id' => $striker->id, 'started' => false, 'on_slot' => 3, 'off_slot' => 4]);
    MatchAppearance::create(['lech_match_id' => $previous->id, 'lech_player_id' => $gone->id, 'started' => true, 'on_slot' => 0, 'off_slot' => 4]);
    $gone->update(['status' => PlayerStatus::Unavailable->value]);

    Livewire::actingAs(reportAdmin())->test('pages::dashboard.match-report', ['lechMatchId' => $match->id])
        ->assertSee('Wisła')
        ->call('copyPreviousLineup')
        ->assertDispatched('ui-toast');

    $copied = MatchAppearance::where('lech_match_id', $match->id)->get()->keyBy('lech_player_id');
    expect($copied->keys()->sort()->values()->all())->toBe([$keeper->id, $striker->id])
        ->and($copied[$keeper->id]->started)->toBeTrue()
        ->and($copied[$striker->id]->started)->toBeFalse()
        ->and($copied[$striker->id]->on_slot)->toBeNull();
});

test('the previous line-up is not copied over an existing one', function () {
    $previous = LechMatch::create(['opponent' => 'Legia', 'kickoff_at' => now()->subWeek()]);
    $match = LechMatch::create(['opponent' => 'Wisła', 'kickoff_at' => now()->subDay()]);
    $keeper = LechPlayer::create(['name' => 'Bartosz Mrozek', 'number' => 1, 'position' => 'goalkeeper']);
    $striker = LechPlayer::create(['name' => 'Mikael Ishak', 'number' => 9, 'position' => 'forward']);
    MatchAppearance::create(['lech_match_id' => $previous->id, 'lech_player_id' => $keeper->id, 'started' => true, 'on_slot' => 0, 'off_slot' => 4]);
    MatchAppearance::create(['lech_match_id' => $match->id, 'lech_player_id' => $striker->id, 'started' => true, 'on_slot' => 0, 'off_slot' => 4]);

    Livewire::actingAs(reportAdmin())->test('pages::dashboard.match-report', ['lechMatchId' => $match->id])
        ->call('copyPreviousLineup');

    expect(MatchAppearance::where('lech_match_id', $match->id)->pluck('lech_player_id')->all())->toBe([$striker->id]);
});

test('matchday questions in the match report carry their settling stage and wait for it during the match', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $match = LechMatch::create(['opponent' => 'Wisła', 'kickoff_at' => now()->subMinutes(55)]);
    $matchday = Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Planned->value,
        'opponent' => 'Wisła', 'kickoff_at' => $match->kickoff_at, 'lech_match_id' => $match->id, 'is_draft' => false]);
    $early = QuestionTemplate::create(['text' => 'Czy Lech strzeli w 1. połowie?', 'settles_at' => 'half_time']);
    $late = QuestionTemplate::create(['text' => 'Czy Lech wygra mecz?', 'settles_at' => 'full_time']);
    $first = MatchdayQuestion::create(['matchday_id' => $matchday->id, 'score_set' => 'league', 'question_template_id' => $early->id, 'position' => 1, 'text' => $early->text]);
    $second = MatchdayQuestion::create(['matchday_id' => $matchday->id, 'score_set' => 'league', 'question_template_id' => $late->id, 'position' => 2, 'text' => $late->text]);

    $page = Livewire::actingAs(reportAdmin())->test('pages::dashboard.match-report', ['lechMatchId' => $match->id, 'matchdayId' => $matchday->id]);

    expect($page->instance()->liveStages)->toBe([$first->id => 'half_time', $second->id => 'full_time']);
    $page->assertSee('1 question settles later')
        ->call('settleQuestion', $first->id, 'yes');

    expect($first->fresh()->correct)->toBeTrue();
});

test('the same question in several sets is settled with one tap', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $match = LechMatch::create(['opponent' => 'Wisła', 'kickoff_at' => now()->subMinutes(100)]);
    $matchday = Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Planned->value,
        'opponent' => 'Wisła', 'kickoff_at' => $match->kickoff_at, 'lech_match_id' => $match->id, 'is_draft' => false]);
    $league = MatchdayQuestion::create(['matchday_id' => $matchday->id, 'score_set' => 'league', 'position' => 1, 'text' => 'Czy Lech wygra mecz?']);
    $cup = MatchdayQuestion::create(['matchday_id' => $matchday->id, 'score_set' => 'cup', 'position' => 1, 'text' => 'Czy Lech wygra mecz?']);

    Livewire::actingAs(reportAdmin())->test('pages::dashboard.match-report', ['lechMatchId' => $match->id, 'matchdayId' => $matchday->id])
        ->call('settleQuestions', [$league->id, $cup->id], 'no');

    expect($league->fresh()->correct)->toBeFalse()
        ->and($cup->fresh()->correct)->toBeFalse();
});
