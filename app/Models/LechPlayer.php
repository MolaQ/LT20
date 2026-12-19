<?php

namespace App\Models;

use App\Enums\PlayerPosition;
use App\Enums\PlayerStatus;
use App\Support\Squad;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Zawodnik z kadry Lecha, do desygnowania przez graczy. Panel `dashboard/lech-squad`, start z `LechSquadSeeder`.
 *
 * @property int $id
 * @property string $name
 * @property int|null $number
 * @property PlayerPosition $position
 * @property bool $is_academy
 * @property PlayerStatus $status
 * @property string|null $status_note powód niedostępności albo odejścia
 * @property Carbon|null $returns_on niedostępny: dzień, od którego sam wraca na „dostępny”
 */
class LechPlayer extends Model
{
    protected $fillable = ['name', 'number', 'position', 'is_academy', 'status', 'status_note', 'returns_on'];

    protected $attributes = ['status' => 'available', 'is_academy' => false];

    protected static function booted(): void
    {
        // Zawodnik niedostępny albo taki, który odszedł, znika ze składów kolejek przed gwizdkiem.
        static::saved(function (LechPlayer $player) {
            if ($player->wasChanged('status') && $player->status !== PlayerStatus::Available) {
                Squad::dropUnavailable($player->id);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'position' => PlayerPosition::class,
            'is_academy' => 'boolean',
            'status' => PlayerStatus::class,
            'returns_on' => 'date',
        ];
    }

    /** @return HasMany<LechPlayerDeparture, $this> */
    public function departures(): HasMany
    {
        return $this->hasMany(LechPlayerDeparture::class);
    }

    /** Opis statusu do podpowiedzi: „Niedostępny: wypożyczony do Wisły, wraca 30.06.2027”. */
    public function statusDescription(): string
    {
        $back = $this->status === PlayerStatus::Unavailable && $this->returns_on ? __('back on :date', ['date' => $this->returns_on->format('d.m.Y')]) : null;
        $parts = array_filter([$this->status_note, is_string($back) ? $back : null]);

        return $this->status->label().($parts !== [] ? ': '.implode(', ', $parts) : '');
    }
}
