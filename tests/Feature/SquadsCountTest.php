<?php

use App\Models\DesignatedPlayer;
use App\Models\LechPlayer;
use App\Models\Tip;
use App\Support\HomeStats;

// Puls kolejki: „ustawione składy” liczą składy (gracz w jednych rozgrywkach) tych, którzy typowali, a nie graczy.

test('squads count every competition of the players who tipped', function () {
    $matchday = recapMatchday('2026-11-29 17:30');
    [$me, $mine] = recapPlayer($matchday, 1, 'Kolejorz');
    [$rival, $theirs] = recapPlayer($matchday, 2, 'Wiara');
    [$late] = recapPlayer($matchday, 3, 'Spóźnieni');
    recapCup($me, $matchday->id, $mine);
    recapCup($rival, $matchday->id, $theirs);
    foreach ([$me, $rival] as $order => $user) {
        Tip::create(['matchday_id' => $matchday->id, 'user_id' => $user->id, 'lech_goals' => 1, 'opponent_goals' => 0, 'saved_at' => now(), 'save_order' => $order + 1]);
    }
    $ishak = LechPlayer::create(['name' => 'Mikael Ishak', 'number' => 9, 'position' => 'forward']);
    $lis = LechPlayer::create(['name' => 'Mateusz Lis', 'number' => 1, 'position' => 'goalkeeper']);
    DesignatedPlayer::create(['matchday_id' => $matchday->id, 'user_id' => $me->id, 'score_set' => 'league', 'lech_player_id' => $ishak->id]);
    DesignatedPlayer::create(['matchday_id' => $matchday->id, 'user_id' => $me->id, 'score_set' => 'cup', 'lech_player_id' => $lis->id]);
    DesignatedPlayer::create(['matchday_id' => $matchday->id, 'user_id' => $rival->id, 'score_set' => 'league', 'lech_player_id' => $ishak->id]);
    DesignatedPlayer::create(['matchday_id' => $matchday->id, 'user_id' => $late->id, 'score_set' => 'league', 'lech_player_id' => $ishak->id]);

    expect(HomeStats::squads($matchday))->toBe(['set' => 3, 'total' => 4]);

    $live = HomeStats::live($matchday);
    expect($live['squads'])->toBe(3)->and($live['squads_total'])->toBe(4);
});
