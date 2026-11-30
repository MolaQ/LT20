<?php

use App\Enums\RoleName;
use App\Models\Competition;
use App\Models\CompetitionEntry;
use App\Models\DesignatedPlayer;
use App\Models\Fixture;
use App\Models\LechPlayer;
use App\Models\SeasonTeam;
use App\Models\User;
use App\Notifications\MatchdayRecap;
use App\Support\Modules;
use App\Support\RecapMail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

// Podsumowanie kolejki: wszystkie rozgrywki w tabeli, kto ze składu punktował, pusty skład, moduł, kanał i kliknięcia.

/** Gracz z wpisem w pucharze tej samej kolejki (obok ligi z recapPlayer). */
function recapCup(User $user, int $matchdayId, CompetitionEntry $leagueEntry): CompetitionEntry
{
    $cup = Competition::firstOrCreate(['season_id' => $leagueEntry->competition->season_id, 'type' => 'cup', 'tier' => 1], ['name' => 'Puchar Polski']);
    $team = SeasonTeam::findOrFail($leagueEntry->season_team_id);

    return CompetitionEntry::create(['competition_id' => $cup->id, 'season_team_id' => $team->id, 'seed' => $team->position]);
}

test('the summary lists every competition, the squad scorers and an empty squad', function () {
    $matchday = recapMatchday('2026-11-29 17:30');
    [$me, $mine] = recapPlayer($matchday, 1, 'Kolejorz');
    [$rival, $theirs] = recapPlayer($matchday, 2, 'Wiara');
    $myCup = recapCup($me, $matchday->id, $mine);
    $theirCup = recapCup($rival, $matchday->id, $theirs);
    Fixture::create(['competition_id' => $mine->competition_id, 'round' => 1, 'home_entry_id' => $mine->id, 'away_entry_id' => $theirs->id, 'home_goals' => 3, 'away_goals' => 1]);
    Fixture::create(['competition_id' => $myCup->competition_id, 'round' => 1, 'home_entry_id' => $theirCup->id, 'away_entry_id' => $myCup->id, 'home_goals' => 2, 'away_goals' => 2]);
    $ishak = LechPlayer::create(['name' => 'Mikael Ishak', 'number' => 9, 'position' => 'forward']);
    DesignatedPlayer::create(['matchday_id' => $matchday->id, 'user_id' => $me->id, 'score_set' => 'league', 'lech_player_id' => $ishak->id,
        'counted' => true, 'matches' => 1, 'goals' => 2, 'assists' => 1]);

    $recap = RecapMail::for($me, $matchday);

    expect($recap['rows'])->toBe([
        ['competition' => 'Ekstraklasa', 'mine' => 3, 'theirs' => 1, 'rival' => 'Wiara'],
        ['competition' => 'Puchar Polski', 'mine' => 2, 'theirs' => 2, 'rival' => 'Wiara'],
    ])
        ->and($recap['squad'])->toBe([['name' => 'Mikael Ishak', 'goals' => 2, 'assists' => 1, 'clean' => false]])
        ->and($recap['empty'])->toBe(['Puchar Polski']);

    $html = (string) (new MatchdayRecap($matchday, $recap))->toMail($me)->render();
    expect($html)->toContain('<table')->toContain('Puchar Polski')->toContain('Mikael Ishak');
});

test('the summary module can be turned off', function () {
    $this->travelTo(Carbon::parse('2026-11-30 09:05'));
    $matchday = recapMatchday('2026-11-29 17:30');
    recapPlayer($matchday, 1, 'Kolejorz');
    Modules::set(Modules::RECAP_MAIL, false);

    expect(RecapMail::tick())->toBe(0)
        ->and($matchday->fresh()->recap_email_at)->toBeNull();
});

test('the button in the email counts one click and opens the game', function () {
    $matchday = recapMatchday('2026-11-29 17:30');
    [$me] = recapPlayer($matchday, 1, 'Kolejorz');
    $link = RecapMail::link($matchday, $me, 'tips');

    $this->get($link)->assertRedirect(route('tips'));
    $this->get($link)->assertRedirect(route('tips'));

    expect(DB::table('recap_clicks')->where('matchday_id', $matchday->id)->count())->toBe(1);
});

test('the player chooses how to get the summary', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::settings.notifications')->set('recapChannel', 'push');
    $user->refresh();
    expect($user->email_recap)->toBeFalse()
        ->and($user->wantsPush('results'))->toBeTrue();

    Livewire::actingAs($user)->test('pages::settings.notifications')->set('recapChannel', 'none');
    expect($user->fresh()->wantsPush('results'))->toBeFalse();
});

test('the admin sees notification statistics', function () {
    $matchday = recapMatchday('2026-11-29 17:30');
    [$me] = recapPlayer($matchday, 1, 'Kolejorz');
    $matchday->forceFill(['recap_email_at' => now(), 'recap_sent' => 4])->save();
    DB::table('recap_clicks')->insert(['matchday_id' => $matchday->id, 'user_id' => $me->id, 'clicked_at' => now()]);
    Role::findOrCreate(RoleName::Admin->value, 'web');
    $admin = User::factory()->create();
    $admin->assignRole(RoleName::Admin->value);

    $page = Livewire::actingAs($admin)->test('pages::dashboard.notification-stats')->assertSee(__('Summary emails and clicks'));

    expect($page->instance()->recaps[0])->toMatchArray(['sent' => 4, 'clicks' => 1, 'percent' => 25]);
});
