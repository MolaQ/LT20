<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Zgłoszenie wiadomości gracza do administratora (App\Support\DirectMessages::report).
 *
 * @property int $id
 * @property int $direct_message_id
 * @property int $reporter_id
 * @property string|null $reason
 * @property string|null $outcome
 * @property CarbonInterface|null $resolved_at
 * @property CarbonInterface|null $created_at
 */
class MessageReport extends Model
{
    public const DISMISSED = 'dismissed';

    public const REMOVED = 'removed';

    protected $fillable = ['direct_message_id', 'reporter_id', 'reason', 'outcome', 'resolved_at'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    /** @return BelongsTo<DirectMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(DirectMessage::class, 'direct_message_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }
}
