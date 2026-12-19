<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Odejście zawodnika z Lecha (Support\Departures): koniec pobytu, z którego doświadczenie zebrane w klubach graczy
 * trafia do Hall of Fame („Weterani”, sezon season_id).
 *
 * @property int $id
 * @property int $lech_player_id
 * @property int|null $season_id
 * @property Carbon $departed_at
 * @property string|null $note
 * @property-read LechPlayer|null $player
 * @property-read Season|null $season
 */
class LechPlayerDeparture extends Model
{
    protected $fillable = ['lech_player_id', 'season_id', 'departed_at', 'note'];

    protected function casts(): array
    {
        return [
            'departed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<LechPlayer, $this> */
    public function player(): BelongsTo
    {
        return $this->belongsTo(LechPlayer::class, 'lech_player_id');
    }

    /** @return BelongsTo<Season, $this> */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }
}
