<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Rozmowa dwóch graczy (App\Support\DirectMessages). Para zawsze jako user_a_id < user_b_id.
 *
 * @property int $id
 * @property int $user_a_id
 * @property int $user_b_id
 * @property CarbonInterface|null $last_message_at
 * @property int|null $a_read_id
 * @property int|null $b_read_id
 */
class DirectThread extends Model
{
    protected $fillable = ['user_a_id', 'user_b_id', 'last_message_at', 'a_read_id', 'b_read_id'];

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime', 'a_read_id' => 'integer', 'b_read_id' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function userA(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_a_id');
    }

    /** @return BelongsTo<User, $this> */
    public function userB(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_b_id');
    }

    /** @return HasMany<DirectMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(DirectMessage::class)->orderBy('id');
    }

    /**
     * Rozmowy, w których gracz bierze udział.
     *
     * @param  Builder<DirectThread>  $query
     * @return Builder<DirectThread>
     */
    public function scopeFor(Builder $query, int $userId): Builder
    {
        return $query->where(fn ($q) => $q->where('user_a_id', $userId)->orWhere('user_b_id', $userId));
    }

    /**
     * Rozmowy z nieprzeczytaną wiadomością od drugiej strony.
     *
     * @param  Builder<DirectThread>  $query
     * @return Builder<DirectThread>
     */
    public function scopeUnreadFor(Builder $query, int $userId): Builder
    {
        return $query->for($userId)->whereExists(fn ($q) => $q->from('direct_messages')
            ->whereColumn('direct_messages.direct_thread_id', 'direct_threads.id')
            ->where('direct_messages.author_id', '!=', $userId)
            ->whereRaw('direct_messages.id > coalesce(case when direct_threads.user_a_id = ? then direct_threads.a_read_id else direct_threads.b_read_id end, 0)', [$userId]));
    }

    public function otherId(int $userId): int
    {
        return $this->user_a_id === $userId ? $this->user_b_id : $this->user_a_id;
    }

    public function other(int $userId): ?User
    {
        return $this->user_a_id === $userId ? $this->userB : $this->userA;
    }

    public function readIdFor(int $userId): ?int
    {
        return $this->user_a_id === $userId ? $this->a_read_id : $this->b_read_id;
    }

    public function readColumn(int $userId): string
    {
        return $this->user_a_id === $userId ? 'a_read_id' : 'b_read_id';
    }
}
