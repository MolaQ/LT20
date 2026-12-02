<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Wątek wiadomości gracz ↔ administrator (App\Support\Messages).
 *
 * @property int $id
 * @property int $user_id
 * @property string $topic
 * @property string $subject
 * @property CarbonInterface|null $last_message_at
 * @property CarbonInterface|null $user_read_at
 * @property CarbonInterface|null $admin_read_at
 * @property CarbonInterface|null $closed_at
 * @property CarbonInterface|null $created_at
 */
class Conversation extends Model
{
    public const OTHER = 'other';

    public const BAN_APPEAL = 'ban_appeal';

    public const INACTIVE_APPEAL = 'inactive_appeal';

    public const TOPICS = [self::OTHER, self::BAN_APPEAL, self::INACTIVE_APPEAL];

    protected $fillable = ['user_id', 'topic', 'subject', 'last_message_at', 'user_read_at', 'admin_read_at', 'closed_at'];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'user_read_at' => 'datetime',
            'admin_read_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<ConversationMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(ConversationMessage::class)->orderBy('id');
    }

    /**
     * Wątki z nową wiadomością od admina, której gracz nie przeczytał.
     *
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public function scopeUnreadByUser(Builder $query): Builder
    {
        return $query->whereExists(fn ($q) => $q->from('conversation_messages')
            ->whereColumn('conversation_messages.conversation_id', 'conversations.id')
            ->where('from_admin', true)
            ->where(fn ($w) => $w->whereNull('conversations.user_read_at')->orWhereColumn('conversation_messages.created_at', '>', 'conversations.user_read_at')));
    }

    /**
     * Wątki z nową wiadomością od gracza, której admin nie przeczytał.
     *
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public function scopeUnreadByAdmin(Builder $query): Builder
    {
        return $query->whereExists(fn ($q) => $q->from('conversation_messages')
            ->whereColumn('conversation_messages.conversation_id', 'conversations.id')
            ->where('from_admin', false)
            ->where(fn ($w) => $w->whereNull('conversations.admin_read_at')->orWhereColumn('conversation_messages.created_at', '>', 'conversations.admin_read_at')));
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    public function topicLabel(): string
    {
        return self::labelFor($this->topic);
    }

    public static function labelFor(string $topic): string
    {
        return match ($topic) {
            self::BAN_APPEAL => __('Ban appeal'),
            self::INACTIVE_APPEAL => __('Inactive status appeal'),
            default => __('Question or request'),
        };
    }
}
