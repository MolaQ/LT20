<?php

use App\Enums\MatchdayStatus;
use App\Enums\Permission;
use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\QuestionTemplate;
use App\Models\Season;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission as PermissionModel;

// Panel pytań: kolejki sezonu w przygotowaniu (przed startem) i poprawianie treści pytań z banku.

function qaAdmin(): User
{
    PermissionModel::findOrCreate(Permission::SeasonEdit->value, 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo(Permission::SeasonEdit->value);

    return $admin;
}

test('questions can be set for a season that has not started yet', function () {
    $season = Season::create(['number' => 2, 'status' => SeasonStatus::Draft->value]);
    $matchday = Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Planned->value]);
    $template = QuestionTemplate::create(['text' => 'Czy Lech strzeli pierwszy?']);

    Livewire::actingAs(qaAdmin())->test('pages::dashboard.questions')
        ->assertSet('seasonNumber', 2)
        ->call('toggleTemplate', $template->id);

    expect(MatchdayQuestion::where('matchday_id', $matchday->id)->pluck('text')->all())->toBe(['Czy Lech strzeli pierwszy?']);
});

test('each set is built in its own tab and a question used in one set is refused in another', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $matchday = Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Planned->value]);
    $template = QuestionTemplate::create(['text' => 'Czy Lech strzeli pierwszy?']);

    Livewire::actingAs(qaAdmin())->test('pages::dashboard.questions')
        ->set('set', 'cup')
        ->call('toggleTemplate', $template->id)
        ->set('set', 'league')
        ->call('toggleTemplate', $template->id)
        ->assertDispatched('ui-toast');

    expect(MatchdayQuestion::where('matchday_id', $matchday->id)->pluck('score_set')->all())->toBe(['cup']);
});

test('a bank question can be corrected and the change reaches unanswered matchday questions', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $matchday = Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Planned->value]);
    $template = QuestionTemplate::create(['text' => 'Czy Lech strzeli pierwszi?']);
    $question = MatchdayQuestion::create(['matchday_id' => $matchday->id, 'question_template_id' => $template->id, 'position' => 1, 'text' => $template->text]);

    Livewire::actingAs(qaAdmin())->test('pages::dashboard.questions')
        ->call('editTemplate', $template->id)
        ->set('editText', 'Czy Lech strzeli pierwszy?')
        ->call('saveTemplate')
        ->assertHasNoErrors()
        ->assertSet('editingId', null);

    expect($template->fresh()->text)->toBe('Czy Lech strzeli pierwszy?')
        ->and($question->fresh()->text)->toBe('Czy Lech strzeli pierwszy?');
});

test('a question can be edited right from the bank tile', function () {
    Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $template = QuestionTemplate::create(['text' => 'Czy Lech wygra pierwszą połowe?']);

    Livewire::actingAs(qaAdmin())->test('pages::dashboard.questions')
        ->call('editTemplate', $template->id, 'bank')
        ->assertSet('editingWhere', 'bank')
        ->set('editText', 'Czy Lech wygra pierwszą połowę?')
        ->call('saveTemplate')
        ->assertHasNoErrors()
        ->assertSet('editingId', null);

    expect($template->fresh()->text)->toBe('Czy Lech wygra pierwszą połowę?');
});

test('a bank question keeps its settling stage and the edit form saves it', function () {
    Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $template = QuestionTemplate::create(['text' => 'Czy Lech strzeli w 1. połowie?']);

    Livewire::actingAs(qaAdmin())->test('pages::dashboard.questions')
        ->call('editTemplate', $template->id, 'bank')
        ->assertSet('editStage', 'full_time')
        ->set('editStage', 'half_time')
        ->call('saveTemplate')
        ->assertHasNoErrors()
        ->set('newText', 'Czy padnie rzut karny w meczu?')
        ->set('newStage', 'nope')
        ->call('addTemplate')
        ->assertHasErrors('newStage');

    expect($template->fresh()->settles_at)->toBe('half_time');
});

test('during the match only questions that can already be settled are listed, the rest after show all', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $matchday = Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Planned->value, 'kickoff_at' => now()->subMinutes(55)]);
    $early = QuestionTemplate::create(['text' => 'Czy Lech strzeli w 1. połowie?', 'settles_at' => 'half_time']);
    $late = QuestionTemplate::create(['text' => 'Czy Lech wygra cały mecz?', 'settles_at' => 'full_time']);
    foreach ([$early, $late] as $i => $template) {
        MatchdayQuestion::create(['matchday_id' => $matchday->id, 'question_template_id' => $template->id, 'position' => $i + 1, 'text' => $template->text]);
    }

    $page = Livewire::actingAs(qaAdmin())->test('pages::dashboard.questions');
    expect($page->instance()->stageNow)->toBe('half_time')
        ->and($page->instance()->visibleQuestions->pluck('text')->all())->toBe(['Czy Lech strzeli w 1. połowie?']);
    $page->assertSee('1 question settles later');

    $page->set('showAll', true);
    expect($page->instance()->visibleQuestions)->toHaveCount(2);
});

test('before kick-off every question of the set is listed', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $matchday = Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Planned->value, 'kickoff_at' => now()->addDay()]);
    $late = QuestionTemplate::create(['text' => 'Czy Lech wygra cały mecz?', 'settles_at' => 'penalties']);
    MatchdayQuestion::create(['matchday_id' => $matchday->id, 'question_template_id' => $late->id, 'position' => 1, 'text' => $late->text]);

    $page = Livewire::actingAs(qaAdmin())->test('pages::dashboard.questions');
    expect($page->instance()->stageNow)->toBeNull()
        ->and($page->instance()->visibleQuestions)->toHaveCount(1);
});

test('a during-the-match question is listed from the first whistle', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $matchday = Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Planned->value, 'kickoff_at' => now()->subMinutes(10)]);
    $passes = QuestionTemplate::create(['text' => 'Czy Lech wykona 350 podań?', 'settles_at' => 'in_play']);
    $late = QuestionTemplate::create(['text' => 'Czy Lech wygra cały mecz?', 'settles_at' => 'full_time']);
    foreach ([$passes, $late] as $i => $template) {
        MatchdayQuestion::create(['matchday_id' => $matchday->id, 'question_template_id' => $template->id, 'position' => $i + 1, 'text' => $template->text]);
    }

    $page = Livewire::actingAs(qaAdmin())->test('pages::dashboard.questions');
    expect($page->instance()->stageNow)->toBe('first_half')
        ->and($page->instance()->visibleQuestions->pluck('text')->all())->toBe(['Czy Lech wykona 350 podań?']);
});

test('the bank list saves each field on its own and refuses a too short question', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    $matchday = Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Planned->value]);
    $template = QuestionTemplate::create(['text' => 'Czy Lech wykona 350 podan?']);
    $question = MatchdayQuestion::create(['matchday_id' => $matchday->id, 'question_template_id' => $template->id, 'position' => 1, 'text' => $template->text]);

    Livewire::actingAs(qaAdmin())->test('pages::dashboard.questions')
        ->assertSee('Changes save on their own.')
        ->call('updateTemplate', $template->id, 'stage', 'in_play')->assertReturned(true)
        ->call('updateTemplate', $template->id, 'category', ' Podania ')->assertReturned(true)
        ->call('updateTemplate', $template->id, 'text', 'Czy Lech wykona 350 podań?')->assertReturned(true)
        ->call('updateTemplate', $template->id, 'text', 'Krótko')->assertReturned(false)->assertDispatched('ui-toast')
        ->call('updateTemplate', $template->id, 'stage', 'nope')->assertReturned(false);

    $template->refresh();
    expect($template->settles_at)->toBe('in_play')
        ->and($template->category)->toBe('Podania')
        ->and($template->text)->toBe('Czy Lech wykona 350 podań?')
        ->and($question->fresh()->text)->toBe('Czy Lech wykona 350 podań?');
});

test('the bank list cannot be changed without the season edit permission', function () {
    $template = QuestionTemplate::create(['text' => 'Czy Lech wykona 350 podań?']);
    $viewer = User::factory()->create();

    Livewire::actingAs($viewer)->test('pages::dashboard.questions')
        ->call('updateTemplate', $template->id, 'stage', 'in_play')
        ->assertForbidden();

    expect($template->fresh()->settles_at)->toBe('full_time');
});

test('a whole category gets one settling stage at once and the editor groups the bank', function () {
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);
    Matchday::create(['season_id' => $season->id, 'number' => 1, 'status' => MatchdayStatus::Planned->value]);
    $a = QuestionTemplate::create(['text' => 'Czy Lech wykona 350 podań?', 'category' => 'Podania']);
    $b = QuestionTemplate::create(['text' => 'Czy Lech wykona 500 podań?', 'category' => 'Podania']);
    $other = QuestionTemplate::create(['text' => 'Czy padnie rzut karny?', 'category' => 'Karne']);

    Livewire::actingAs(qaAdmin())->test('pages::dashboard.questions')
        ->assertSee('Whole category: settled at...')
        ->call('updateGroupStage', 'Podania', 'in_play');

    expect($a->fresh()->settles_at)->toBe('in_play')
        ->and($b->fresh()->settles_at)->toBe('in_play')
        ->and($other->fresh()->settles_at)->not->toBe('in_play');
});
