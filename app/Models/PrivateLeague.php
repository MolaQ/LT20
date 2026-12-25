<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Prywatna liga znajomych (App\Support\PrivateLeagues): własna tabela członków z punktów gry.
 *
 * @property int $id
 * @property string $name
 * @property int $owner_id
 * @property string $code kod zaproszenia w linku /ligi/zaproszenie/{kod}
 * @property CarbonInterface|null $created_at
 */
class PrivateLeague extends Model
{
    protected $fillable = ['name', 'owner_id', 'code'];

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsToMany<User, $this> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'private_league_members')->withPivot('joined_at');
    }

    public function hasMember(?int $userId): bool
    {
        return $userId !== null && $this->members()->where('users.id', $userId)->exists();
    }

    public function inviteUrl(): string
    {
        return route('leagues.invite', ['code' => $this->code]);
    }
}
