<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Wiadomość w rozmowie dwóch graczy. removed_at: usunięta przez admina po zgłoszeniu.
 *
 * @property int $id
 * @property int $direct_thread_id
 * @property int $author_id
 * @property string $body
 * @property CarbonInterface|null $removed_at
 * @property CarbonInterface|null $created_at
 */
class DirectMessage extends Model
{
    protected $fillable = ['direct_thread_id', 'author_id', 'body', 'removed_at'];

    protected function casts(): array
    {
        return ['removed_at' => 'datetime'];
    }

    /** @return BelongsTo<DirectThread, $this> */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(DirectThread::class, 'direct_thread_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return HasMany<MessageReport, $this> */
    public function reports(): HasMany
    {
        return $this->hasMany(MessageReport::class);
    }
}
