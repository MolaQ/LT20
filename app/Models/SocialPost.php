<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Wpis opublikowany (albo nieudany) na profilu społecznościowym: automatyczny „typowanie otwarte” / „po kolejce”
 * albo ręczny z podglądu grafiki.
 *
 * @property string $kind
 * @property string $status
 * @property string|null $external_id
 */
class SocialPost extends Model
{
    public const OPEN = 'open';

    public const RESULTS = 'results';

    public const MANUAL = 'manual';

    /** Wpis z serii po kolejce (App\Support\SocialRecap). */
    public const RECAP = 'recap';

    public const PUBLISHED = 'published';

    public const FAILED = 'failed';

    protected $fillable = ['provider', 'kind', 'matchday_id', 'user_id', 'message', 'status', 'external_id', 'error'];

    /** @return BelongsTo<Matchday, $this> */
    public function matchday(): BelongsTo
    {
        return $this->belongsTo(Matchday::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Adres wpisu: na Facebooku z id (strona_wpis), na Instagramie zapisany od razu jako permalink. */
    public function url(): ?string
    {
        if (! $this->external_id) {
            return null;
        }

        return str_starts_with($this->external_id, 'http') ? $this->external_id : 'https://www.facebook.com/'.$this->external_id;
    }
}
