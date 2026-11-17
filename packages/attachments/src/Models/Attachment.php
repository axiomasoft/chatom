<?php

declare(strict_types=1);

namespace Chatom\Attachments\Models;

use Chatom\Attachments\Enums\MediaState;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Chatom\Spaces\Models\Concerns\ResolvesConfiguredModel;
use Chatom\Storage\Enums\MediaKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Stored-file metadata attached to a message; the binary lives behind the
 * StorageDriver, only this row is persisted.
 *
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property MediaKind $type
 * @property string $url
 * @property int $size_bytes
 * @property string|null $name
 * @property array<string, mixed>|null $meta
 * @property MediaState $state
 * @property string|null $storage_key
 * @property string|null $storage_driver
 * @property string|null $channel_id
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property string|null $message_id
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class Attachment extends Model
{
    use HasChatomKey;
    use ResolvesConfiguredModel;

    protected $fillable = [
        'message_id',
        'type',
        'url',
        'size_bytes',
        'name',
        'meta',
        'state',
        'storage_key',
        'storage_driver',
        'channel_id',
        'actor_type',
        'actor_id',
    ];

    /**
     * Base entity key for per-space subclasses. Unused on the default
     * space, where getTable() resolves through Support\Config.
     */
    protected string $chatomEntity = 'attachments';

    protected static function configuredModelClass(): string
    {
        $class = static::chatomSettings(StorageSettings::class)->model('attachment');
        assert(is_a($class, self::class, true));

        return $class;
    }

    public function getTable(): string
    {
        return static::chatomSettings(StorageSettings::class)->table('attachments');
    }

    /**
     * @deprecated Host-only relation. First-party readers use message snapshots.
     *
     * @return BelongsTo<Message, $this>
     */
    public function message(): BelongsTo
    {
        /** @var class-string<Message> $related */
        $related = static::chatomSettings(StorageSettings::class)->model('message');

        return $this->belongsTo(related: $related, foreignKey: 'message_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => MediaKind::class,
            'size_bytes' => 'integer',
            'position' => 'integer',
            'meta' => 'array',
            'state' => MediaState::class,
        ];
    }
}
