<?php

namespace App\Support;

use App\Models\PrivateLeague;
use App\Models\Season;
use App\Models\TeamScore;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PrivateLeagues
{
    public const MAX_OWNED = 1;

    public static function create(User $owner, string $name): PrivateLeague
    {
        $season = Season::current();
        if (! $season) {
            throw new DomainException(__('There is no active season right now.'));
        }

        return DB::transaction(function () use ($owner, $name, $season): PrivateLeague {
            $owned = PrivateLeague::where('season_id', $season->id)
                ->where('owner_id', $owner->id)
                ->lockForUpdate()
                ->count();

            if ($owned >= self::MAX_OWNED) {
                throw new DomainException(__('You can create one private league per season.'));
            }

            $league = PrivateLeague::create([
                'season_id' => $season->id,
                'owner_id' => $owner->id,
                'name' => trim($name),
                'invite_code' => self::inviteCode(),
            ]);
            $league->members()->attach($owner->id, ['joined_at' => now()]);

            return $league;
        });
    }

    public static function join(PrivateLeague $league, User $user): PrivateLeague
    {
        return DB::transaction(function () use ($league, $user): PrivateLeague {
            $league = PrivateLeague::lockForUpdate()->findOrFail($league->id);

            if ($league->members()->whereKey($user->id)->exists()) {
                return $league;
            }

            if ($league->members()->count() >= PrivateLeague::MAX_MEMBERS) {
                throw new DomainException(__('This private league is full.'));
            }

            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $memberships = PrivateLeague::where('season_id', $league->season_id)
                ->whereHas('members', fn ($query) => $query->whereKey($user->id))
                ->count();

            if ($memberships >= PrivateLeague::MAX_MEMBERSHIPS) {
                throw new DomainException(__('You can join up to :count private leagues in one season.', ['count' => PrivateLeague::MAX_MEMBERSHIPS]));
            }

            $league->members()->attach($user->id, ['joined_at' => now()]);

            return $league;
        });
    }

    public static function remove(PrivateLeague $league, User $owner, User $member): void
    {
        if ($league->owner_id !== $owner->id) {
            throw new DomainException(__('Only the league owner can manage members.'));
        }
        if ($league->owner_id === $member->id) {
            throw new DomainException(__('The league owner cannot be removed.'));
        }

        $league->members()->detach($member->id);
    }

    /**
     * Ranking punktów za typ: jedna wartość 0-3 na rozliczoną kolejkę, bez mnożenia przez typy rozgrywek.
     *
     * @return list<array{place: int, user: User, points: int, tips: int, exact: int, diff: int, outcome: int}>
     */
    public static function ranking(PrivateLeague $league): array
    {
        $members = $league->members()->get()->keyBy('id');
        $scores = TeamScore::query()
            ->whereIn('user_id', $members->keys())
            ->where('has_tip', true)
            ->whereHas('matchday', fn ($query) => $query->where('season_id', $league->season_id))
            ->get(['user_id', 'matchday_id', 'tip_points', 'exact_hit', 'diff_hit', 'outcome_hit']);

        $rows = $members->map(function (User $user) use ($scores): array {
            $matchdays = $scores->where('user_id', $user->id)->groupBy('matchday_id');
            $points = $matchdays->sum(fn (Collection $day) => (int) $day->max('tip_points'));
            $exact = $matchdays->filter(fn (Collection $day) => $day->contains('exact_hit', true))->count();
            $diff = $matchdays->filter(fn (Collection $day) => $day->contains('diff_hit', true))->count();
            $outcome = $matchdays->filter(fn (Collection $day) => $day->contains('outcome_hit', true))->count();

            return [
                'user' => $user,
                'points' => $points,
                'tips' => $matchdays->count(),
                'exact' => $exact,
                'diff' => $diff,
                'outcome' => $outcome,
            ];
        })->sort(fn (array $left, array $right): int => [
            $right['points'], $right['exact'], $right['diff'], $right['outcome'], $right['tips'], -$left['user']->id,
        ] <=> [
            $left['points'], $left['exact'], $left['diff'], $left['outcome'], $left['tips'], -$right['user']->id,
        ])->values();

        $ranking = [];
        foreach ($rows as $index => $row) {
            $ranking[] = ['place' => $index + 1] + $row;
        }

        return $ranking;
    }

    private static function inviteCode(): string
    {
        do {
            $code = Str::upper(Str::random(8));
        } while (PrivateLeague::where('invite_code', $code)->exists());

        return $code;
    }
}
