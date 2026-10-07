<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Configuration\Data\StorageSettings;
use Chatom\Messages\Models\Message;
use Chatom\Support\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Thin stateful-extension child model for the in-tests `test.counter` kind,
 * mirroring the Attachment / Reaction child models: HasChatomKey, $guarded, a
 * message() relation resolved through the config model map, and casts for the
 * jsonb `data` and the smallint `version`. Its row is keyed by the document
 * node's instance_id and written by PersistExtensionNodeState; an action handler would
 * advance its `data.count` in Slice 6 — TODO(slice-6).
 *
 * A real stateful kind (chatom.poll, Slice 7) ships exactly this shape in its own
 * package; this fixture stands in so core can prove the generic mechanism without
 * a built-in stateful extension.
 *
 * @property string $instance_id
 * @property int $version
 * @property array<string, mixed>|null $data
 * @property string|null $source_type
 * @property string|null $source_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
final class CounterExtension extends Model
{
    use HasChatomKey;

    /**
     * The fixture child table. A real kind resolves this through its space table
     * map / prefix; the fixture pins one default-space name.
     */
    protected $table = 'chatom_test_counter_extensions';

    protected $guarded = [];

    public function getTable(): string
    {
        return $this->table ?? 'chatom_test_counter_extensions';
    }

    /**
     * @return BelongsTo<Message, $this>
     */
    public function message(): BelongsTo
    {
        /** @var class-string<Message> $related */
        $related = self::chatomSettings(StorageSettings::class)->model('message');

        return $this->belongsTo(related: $related, foreignKey: 'message_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'data' => 'array',
        ];
    }
}
