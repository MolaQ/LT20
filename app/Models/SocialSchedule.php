<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Zaplanowany wpis na Facebooku: gotowa grafika (source image, plik w storage/app/social) albo tabela rozgrywek
 * rysowana w chwili publikacji (source table). Status: pending → published / failed, albo cancelled.
 *
 * @property string $source
 * @property string|null $image_path
 * @property list<string>|null $images
 * @property int|null $matchday_id
 * @property string|null $recap
 * @property string|null $link
 * @property list<string>|null $networks facebook, instagram; null = wszędzie
 * @property string $message
 * @property Carbon $publish_at
 * @property string $status
 */
class SocialSchedule extends Model
{
    public const IMAGE = 'image';

    public const TABLE = 'table';

    /** Wpis serii po kolejce (App\Support\SocialRecap): gotowe grafiki w images, rodzaj w recap. */
    public const RECAP = 'recap';

    public const PENDING = 'pending';

    public const PUBLISHED = 'published';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    protected $fillable = ['source', 'competition_id', 'matchday_id', 'recap', 'image_path', 'images', 'message', 'link', 'networks', 'publish_at', 'status', 'social_post_id', 'error', 'user_id'];

    protected function casts(): array
    {
        return ['publish_at' => 'datetime', 'images' => 'array', 'networks' => 'array'];
    }

    /** Czy wpis idzie na daną sieć (facebook, instagram); bez wyboru: na wszystkie. */
    public function wants(string $network): bool
    {
        return $this->networks === null || in_array($network, $this->networks, true);
    }

    /** @return BelongsTo<Competition, $this> */
    public function competition(): BelongsTo
    {
        return $this->belongsTo(Competition::class);
    }

    /** @return BelongsTo<SocialPost, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(SocialPost::class, 'social_post_id');
    }
}
