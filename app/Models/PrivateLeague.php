<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Prywatna tabela znajomych w obrębie jednego sezonu. */
class PrivateLeague extends Model
{
    public const MAX_MEMBERS = 50;

    public const MAX_MEMBERSHIPS = 5;

    protected $fillable = ['season_id', 'owner_id', 'name', 'invite_code'];

    /** @return BelongsTo<Season, $this> */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsToMany<User, $this> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'private_league_members')
            ->withPivot(['joined_at'])
            ->withTimestamps();
    }

    public function inviteUrl(): string
    {
        return route('private-leagues.invite', $this->invite_code);
    }
}
