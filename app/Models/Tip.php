<?php

namespace App\Models;

use App\Support\ScoreLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Typ gracza na wynik meczu Lecha. W bazie gole Lecha i rywala (niezależnie od tego, kto gra u siebie),
 * na ekranie zawsze gospodarz:gość (score()).
 *
 * @property int $matchday_id
 * @property int $user_id
 * @property int $lech_goals
 * @property int $opponent_goals
 * @property Carbon $saved_at
 * @property Carbon|null $created_at
 * @property int|null $save_order numer ostatniego zapisu (tip_saves.id): mniejszy = wcześniejszy, rozstrzyga remisy
 */
class Tip extends Model
{
    protected $fillable = ['matchday_id', 'user_id', 'lech_goals', 'opponent_goals', 'saved_at', 'save_order'];

    /**
     * Zapis dat z mikrosekundami: bez tego Eloquent obcina saved_at do pełnych sekund, a w pucharze remis
     * rozstrzyga wcześniejszy zapis typu (regulamin, punkt 7.3), więc typy z tej samej sekundy wyglądałyby na równe.
     */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'lech_goals' => 'integer',
            'opponent_goals' => 'integer',
            'save_order' => 'integer',
            'saved_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    public function matchday(): BelongsTo
    {
        return $this->belongsTo(Matchday::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * "2:1" w kolejności gospodarz:gość. Bez podanego $lechHome sprawdza mecz kolejki
     * (przy wielu typach lepiej podać go wprost, by nie wczytywać kolejki dla każdego typu).
     */
    public function score(?bool $lechHome = null): string
    {
        if ($lechHome === null) {
            $matchday = $this->matchday;
            $lechHome = $matchday instanceof Matchday ? $matchday->is_home : true;
        }

        return ScoreLine::format($lechHome, $this->lech_goals, $this->opponent_goals);
    }
}
