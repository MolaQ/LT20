<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Wiadomość w wątku gracz ↔ administrator.
 *
 * @property int $id
 * @property int $conversation_id
 * @property int|null $author_id
 * @property bool $from_admin
 * @property string $body
 * @property CarbonInterface|null $created_at
 */
class ConversationMessage extends Model
{
    protected $fillable = ['conversation_id', 'author_id', 'from_admin', 'body'];

    protected function casts(): array
    {
        return ['from_admin' => 'boolean'];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
