<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Grafika w zestawie do ręcznej publikacji na X (App\Support\XQueue): strona galerii (source) i tytuł grafiki.
 *
 * @property int $id
 * @property string $set summary albo promo
 * @property string $source klucz strony z App\Support\SocialGallery
 * @property string $title tytuł grafiki (data-share-title)
 * @property string $repeat matchday, tips, daily albo rotate
 * @property int $position
 * @property CarbonInterface|null $published_at
 * @property int|null $published_matchday_id
 * @property int|null $published_tips
 */
class XQueueItem extends Model
{
    protected $table = 'x_queue_items';

    protected $fillable = ['set', 'source', 'title', 'repeat', 'position', 'published_at', 'published_matchday_id', 'published_tips'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'published_at' => 'datetime',
            'published_matchday_id' => 'integer',
            'published_tips' => 'integer',
        ];
    }
}
