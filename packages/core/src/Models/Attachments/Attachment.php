<?php

declare(strict_types=1);

namespace Chatom\Models\Attachments;

use Chatom\Enums\Attachments\AttachmentType;
use Chatom\Models\Concerns\HasChatomKey;
use Chatom\Models\Messages\Message;
use Chatom\Support\Config;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stored-file metadata attached to a message; the binary lives behind the
 * StorageDriver, only this row is persisted.
 *
 * @property AttachmentType $type
 * @property string $url
 * @property int $size_bytes
 * @property string|null $name
 * @property array<string, mixed>|null $meta
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
class Attachment extends Model
{
    use HasChatomKey;

    protected $guarded = [];

    /**
     * Base entity key for per-panel subclasses (D13). Unused on the default
     * panel, where getTable() resolves through Support\Config.
     */
    protected string $chatomEntity = 'attachments';

    public function getTable(): string
    {
        return Config::table('attachments');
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
            'type' => AttachmentType::class,
            'size_bytes' => 'integer',
            'meta' => 'array',
        ];
    }
}
