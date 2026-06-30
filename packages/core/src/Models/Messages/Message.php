<?php

declare(strict_types=1);

namespace Chatom\Models\Messages;

use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageType;
use Chatom\Models\Attachments\Attachment;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Concerns\HasChatomKey;
use Chatom\Models\Concerns\HasExtraData;
use Chatom\Models\Reactions\Reaction;
use Chatom\Support\Config;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A message posted to a channel: its kind, body, acceptance status and the
 * threading / reply pointers.
 *
 * @property MessageType $type
 * @property array<string, mixed>|null $content
 * @property string|null $body
 * @property MessageStatus $status
 * @property bool $silent
 * @property int $reply_count
 * @property string|null $client_message_id
 * @property array<string, mixed>|null $reaction_summary
 * @property Carbon|null $edited_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
class Message extends Model
{
    use HasChatomKey;
    use HasExtraData;
    use SoftDeletes;

    protected $guarded = [];

    /**
     * Base entity key for per-panel subclasses (D13). Unused on the default
     * panel, where getTable() resolves through Support\Config.
     */
    protected string $chatomEntity = 'messages';

    public function getTable(): string
    {
        return Config::table('messages');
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
    public function replyTo(): BelongsTo
    {
        /** @var class-string<Message> $related */
        $related = Config::model('message');

        return $this->belongsTo(related: $related, foreignKey: 'reply_to_id');
    }

    /**
     * @return HasMany<Reaction, $this>
     */
    public function reactions(): HasMany
    {
        /** @var class-string<Reaction> $related */
        $related = Config::model('reaction');

        return $this->hasMany(related: $related, foreignKey: 'message_id');
    }

    /**
     * @return HasMany<Attachment, $this>
     */
    public function attachments(): HasMany
    {
        /** @var class-string<Attachment> $related */
        $related = Config::model('attachment');

        return $this->hasMany(related: $related, foreignKey: 'message_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => MessageType::class,
            'content' => 'array',
            'status' => MessageStatus::class,
            'silent' => 'boolean',
            'reply_count' => 'integer',
            'reaction_summary' => 'array',
            'edited_at' => 'datetime',
        ];
    }
}
