<?php

declare(strict_types=1);

namespace Chatom\Reactions;

use Chatom\Models\Concerns\HasChatomKey;
use Chatom\Models\Messages\Message;
use Chatom\Support\Config;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An emoji reaction left by an actor on a message.
 *
 * Config and caller-public FQCN remain {@see \Chatom\Models\Reactions\Reaction} (ADR-0003).
 *
 * @property string $emoji
 * @property Carbon|null $created_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
class Reaction extends Model
{
    use HasChatomKey;

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * Base entity key for per-panel subclasses (D13). Unused on the default
     * panel, where getTable() resolves through Support\Config.
     */
    protected string $chatomEntity = 'reactions';

    public function getTable(): string
    {
        return $this->table ?? Config::table('reactions');
    }

    /**
     * @return BelongsTo<Message, $this>
     */
    public function message(): BelongsTo
    {
        /** @var class-string<Message> $related */
        $related = Config::model('message');

        return $this->belongsTo(related: $related, foreignKey: 'message_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
