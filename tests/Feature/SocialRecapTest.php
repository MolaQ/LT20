<?php

use App\Enums\MatchdayStatus;
use App\Enums\SeasonStatus;
use App\Models\Bot;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\Fixture;
use App\Models\Matchday;
use App\Models\MatchdayQuestion;
use App\Models\QuestionAnswer;
use App\Models\Season;
use App\Models\SeasonTeam;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\SocialSchedule;
use App\Models\User;
use App\Support\Graphic;
use App\Support\RecapImage;
use App\Support\SocialRecap;
use App\Support\SocialSchedules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

// Seria wpisów po kolejce (App\Support\SocialRecap): ustawienia, terminy w oknie 8–22, dane wpisów i publikacja albumu.

function recapPage(): SocialAccount
{
    config(['services.facebook.app_id' => '123', 'services.facebook.app_secret' => 'secret']);

    return SocialAccount::create(['provider' => 'facebook', 'account_id' => '999', 'name' => 'Strona Rekap', 'token' => 'page-token']);
}

function socialRecapMatchday(): Matchday
{
    $season = Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);

    return Matchday::create(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Legia Warszawa', 'is_home' => true,
        'kickoff_at' => now()->subDay(), 'status' => MatchdayStatus::Played->value, 'lech_goals' => 2, 'opponent_goals' => 1]);
}

function recapEntry(Competition $competition, array $team): CompetitionEntry
{
    $seasonTeam = SeasonTeam::create($team + ['season_id' => $competition->season_id]);

    return CompetitionEntry::create(['competition_id' => $competition->id, 'season_team_id' => $seasonTeam->id, 'seed' => $seasonTeam->position]);
}

test('settings keep the saved order, add new items at the end and remember switched off posts', function () {
    $page = recapPage();
    SocialRecap::save($page, ['rags', 'fans', 'unknown'], ['badges']);

    $settings = SocialRecap::settings($page->fresh());
    expect(array_slice(array_column($settings, 'key'), 0, 2))->toBe(['rags', 'fans'])
        ->and(count($settings))->toBe(count(SocialRecap::items()))
        ->and(collect($settings)->firstWhere('key', 'badges')['on'])->toBeFalse()
        ->and(collect($settings)->firstWhere('key', 'fans')['on'])->toBeTrue();
});

test('slots run every half hour between 8:00 and 22:00 and move to the next morning', function () {
    expect(SocialRecap::firstSlot(Carbon::parse('2026-12-04 06:10'))->format('Y-m-d H:i'))->toBe('2026-12-04 08:00')
        ->and(SocialRecap::firstSlot(Carbon::parse('2026-12-04 10:10'))->format('H:i'))->toBe('10:30')
        ->and(SocialRecap::firstSlot(Carbon::parse('2026-12-04 10:40'))->format('H:i'))->toBe('11:00')
        ->and(SocialRecap::nextSlot(Carbon::parse('2026-12-04 21:30'))->format('Y-m-d H:i'))->toBe('2026-12-04 22:00')
        ->and(SocialRecap::nextSlot(Carbon::parse('2026-12-04 22:00'))->format('Y-m-d H:i'))->toBe('2026-12-05 08:00')
        ->and(SocialRecap::firstSlot(Carbon::parse('2026-12-04 23:15'))->format('Y-m-d H:i'))->toBe('2026-12-05 08:00');
});

test('long lists are split evenly across graphics', function () {
    expect(array_map('count', RecapImage::split(range(1, 11), 8)))->toBe([6, 5])
        ->and(array_map('count', RecapImage::split(range(1, 8), 8)))->toBe([8])
        ->and(array_map('count', RecapImage::split(range(1, 17), 8)))->toBe([6, 6, 5])
        ->and(RecapImage::split([], 8))->toBe([]);
});

test('no visor and double guard find teams with all five answers on one side', function () {
    $matchday = socialRecapMatchday();
    $questions = collect(range(1, 5))->map(fn ($i) => MatchdayQuestion::create(['matchday_id' => $matchday->id, 'score_set' => 'league', 'position' => $i, 'text' => 'Pytanie '.$i]));
    $attacker = User::factory()->create(['team_name' => 'Atak FC']);
    $mixed = User::factory()->create(['team_name' => 'Mieszany FC']);
    $guard = User::factory()->create(['team_name' => 'Garda FC']);
    foreach ($questions as $i => $q) {
        QuestionAnswer::create(['matchday_question_id' => $q->id, 'user_id' => $attacker->id, 'score_set' => 'league', 'answer' => true, 'side' => 'attack']);
        QuestionAnswer::create(['matchday_question_id' => $q->id, 'user_id' => $mixed->id, 'score_set' => 'league', 'answer' => true, 'side' => $i === 0 ? 'defense' : 'attack']);
        QuestionAnswer::create(['matchday_question_id' => $q->id, 'user_id' => $guard->id, 'score_set' => 'league', 'answer' => false, 'side' => 'defense']);
    }

    expect(array_column(SocialRecap::allOnOneSide($matchday, 'attack'), 0))->toBe(['Atak FC'])
        ->and(array_column(SocialRecap::allOnOneSide($matchday, 'defense'), 0))->toBe(['Garda FC']);
});

test('the series is planned once per matchday with a post per slot and skips posts without data', function () {
    if (! Graphic::available()) {
        $this->markTestSkipped('GD with FreeType is not available.');
    }
    Storage::fake('local');
    $page = recapPage();
    $matchday = socialRecapMatchday();
    $league = Competition::create(['season_id' => $matchday->season_id, 'type' => 'league', 'tier' => 1, 'name' => 'Ekstraklasa']);
    $human = recapEntry($league, ['position' => 1, 'user_id' => User::factory()->create(['team_name' => 'Ada FC'])->id]);
    $robot = recapEntry($league, ['position' => 2, 'bot_id' => Bot::create(['name' => 'Robo Lech', 'sort_order' => 1, 'is_active' => true])->id]);
    Fixture::create(['competition_id' => $league->id, 'round' => 1, 'home_entry_id' => $human->id, 'away_entry_id' => $robot->id, 'home_goals' => 1, 'away_goals' => 11]);
    // Tylko trzy wpisy włączone: mokre szmaty, 10 pękła i wyścig (bez danych, więc pominięty).
    SocialRecap::save($page, ['rags', 'ten', 'awards'], array_values(array_diff(array_keys(SocialRecap::items()), ['rags', 'ten', 'awards'])));

    $count = SocialRecap::plan($matchday, Carbon::parse('2026-12-04 21:20'));

    $schedules = SocialSchedule::where('source', SocialSchedule::RECAP)->orderBy('publish_at')->get();
    expect($count)->toBe(2)
        ->and($schedules->pluck('recap')->all())->toBe(['rags', 'ten'])
        ->and($schedules[0]->publish_at->format('Y-m-d H:i'))->toBe('2026-12-04 21:30')
        ->and($schedules[1]->publish_at->format('Y-m-d H:i'))->toBe('2026-12-04 22:00')
        ->and($schedules[0]->message)->toContain('Ada FC')
        ->and(Storage::disk('local')->exists($schedules[0]->images[0]))->toBeTrue()
        ->and(SocialRecap::planned($matchday))->toBeTrue();
});

test('a recap post with several graphics goes out as one album and the files are removed', function () {
    Storage::fake('local');
    recapPage();
    $matchday = socialRecapMatchday();
    Storage::disk('local')->put('social/a.png', 'png-a');
    Storage::disk('local')->put('social/b.png', 'png-b');
    $schedule = SocialSchedule::create(['source' => SocialSchedule::RECAP, 'matchday_id' => $matchday->id, 'recap' => 'rags',
        'image_path' => 'social/a.png', 'images' => ['social/a.png', 'social/b.png'], 'message' => 'Mokre szmaty', 'link' => 'https://lechtyper.pl/results', 'publish_at' => now()->subMinute()]);
    Http::fake([
        'graph.facebook.com/*/999/photos' => Http::sequence()->push(['id' => 'p1'])->push(['id' => 'p2']),
        'graph.facebook.com/*/999/feed' => Http::response(['id' => '999_77']),
    ]);

    SocialSchedules::due();

    $post = SocialPost::where('provider', 'facebook')->sole();
    expect($schedule->fresh()->status)->toBe(SocialSchedule::PUBLISHED)
        ->and($post->kind)->toBe(SocialPost::RECAP)
        ->and($post->external_id)->toBe('999_77')
        ->and(Storage::disk('local')->exists('social/a.png'))->toBeFalse()
        ->and(Storage::disk('local')->exists('social/b.png'))->toBeFalse();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/999/feed')
        && str_contains((string) $request['attached_media[1]'], 'p2')
        && str_contains((string) $request['message'], 'https://lechtyper.pl/results'));
});

test('each series post keeps its own networks and the order can be dragged', function () {
    config(['services.facebook.app_id' => '123', 'services.facebook.app_secret' => 'secret']);
    $page = SocialAccount::create(['provider' => 'facebook', 'account_id' => '999', 'name' => 'Strona', 'token' => 't']);

    SocialRecap::save($page, ['tables', 'fans'], [], ['tables' => ['facebook'], 'fans' => ['facebook', 'instagram', 'x']]);
    $settings = collect(SocialRecap::settings($page->fresh()))->keyBy('key');

    expect(array_slice(array_column(SocialRecap::settings($page->fresh()), 'key'), 0, 2))->toBe(['tables', 'fans'])
        ->and($settings['tables']['networks'])->toBe(['facebook'])
        ->and($settings['fans']['networks'])->toBe(['facebook', 'instagram'])
        ->and($settings['rags']['networks'])->toBe(['facebook', 'instagram']);
});
