<?php

declare(strict_types=1);

namespace Chatom\Pins\Models;

use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Config;
use Chatom\Messages\Models\Message;
use Chatom\Support\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A pinned message within a channel.
 *
 * @property Carbon $pinned_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
class Pin extends Model
{
    use HasChatomKey;

    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $guarded = [];

    /**
     * Base entity key for per-space subclasses (D13). Unused on the default
     * space, where getTable() resolves through Support\Config.
     */
    protected string $chatomEntity = 'pins';

    public function getTable(): string
    {
        return $this->table ?? Config::table('pins');
    }

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        /** @var class-string<Channel> $related */
        $related = Config::model('channel');

        return $this->belongsTo(related: $related, foreignKey: 'channel_id');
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
            'pinned_at' => 'datetime',
        ];
    }
}
