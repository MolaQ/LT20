<?php

namespace App\Models;

use App\Support\BotNames;
use App\Support\PageCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Bot: zespół bez właściciela z nazwą edytowalną w panelu admina.
 * Pula 512 botów jest tworzona przez BotsSeeder.
 *
 * @property int $sort_order
 * @property string $name
 * @property bool $is_active
 * @property array<string, mixed>|null $crest herb bota (App\Support\Crests)
 * @property string|null $crest_core
 * @property Carbon|null $waiting_since od kiedy pauzuje (kolejka oczekujących)
 */
class Bot extends Model
{
    protected $fillable = ['sort_order', 'name', 'is_active', 'waiting_since'];

    /** Nowa nazwa bota odświeża zapamiętane bloki stron (App\Support\PageCache). */
    protected static function booted(): void
    {
        static::updated(function (self $bot): void {
            if ($bot->wasChanged('name')) {
                PageCache::flush();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'waiting_since' => 'datetime',
            'crest' => 'array',
        ];
    }

    /**
     * Aktywne są tylko boty z listy sezonu (pozostałe pauzują w puli, np. spoza 520 miejsc po awansach i spadkach).
     * Bot, który właśnie zaczyna pauzę, staje na końcu kolejki oczekujących (waiting_since = teraz).
     */
    public static function syncActive(int $seasonId): void
    {
        $listed = SeasonTeam::where('season_id', $seasonId)->whereNotNull('bot_id')->select('bot_id');

        self::query()->whereIn('id', $listed)->update(['is_active' => true, 'waiting_since' => null]);
        self::query()->whereNotIn('id', $listed)->whereNull('waiting_since')->update(['is_active' => false, 'waiting_since' => now()]);
        self::query()->whereNotIn('id', $listed)->update(['is_active' => false]);
    }

    /**
     * Kolejka oczekujących przy włączaniu botów (dopełnienie listy, miejsce zbanowanego, rotacja z ostatniego poziomu):
     * wchodzi bot, który czeka najdłużej (nigdy niegrające pierwsze), przy tej samej dacie według sort_order.
     *
     * @param  Builder<self>  $query
     */
    public function scopeQueue($query): void
    {
        $query->orderByRaw('waiting_since is not null')->orderBy('waiting_since')->orderBy('sort_order');
    }

    /**
     * Legendy: boty z co najmniej jednym trofeum Hall of Fame (subtelny znaczek przy nazwie).
     *
     * @return array<int, true> id bota => true
     */
    public static function legendIds(): array
    {
        return once(fn (): array => array_fill_keys(
            HallOfFameAward::query()->whereNotNull('bot_id')->whereNotNull('trophy')->distinct()->pluck('bot_id')->map(fn ($id) => (int) $id)->all(),
            true,
        ));
    }

    public function isLegend(): bool
    {
        return isset(self::legendIds()[$this->id]);
    }

    /** Adres profilu /bots/{id}-{nazwa}, jak przy zespołach graczy. */
    public function getRouteKey(): string
    {
        return $this->getKey().'-'.Str::slug($this->name);
    }

    /** Z adresu liczy się tylko id na początku, więc linki działają też po zmianie nazwy. */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return $this->newQuery()->whereKey((int) $value)->first();
    }

    /** Domyślna nazwa tego slotu z App\Support\BotNames (do przywracania). */
    public function defaultName(): ?string
    {
        return BotNames::forSlot($this->sort_order);
    }

    /** Czy admin zmienił nazwę względem domyślnej? */
    public function isRenamed(): bool
    {
        return $this->name !== $this->defaultName();
    }
}
