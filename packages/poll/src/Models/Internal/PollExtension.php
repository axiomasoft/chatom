<?php

declare(strict_types=1);

namespace Chatom\Poll\Models\Internal;

use BackedEnum;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Messages\Models\Message;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * The poll INSTANCE child row (`chatom_polls`), keyed by the document
 * node's instance_id and created by core's PersistExtensionNodeState / ExtensionChildWriter.
 * Thin, mirroring the Attachment / Reaction / CounterExtension child models:
 * HasChatomKey, $guarded, a message() relation through the config model map, casts
 * for the jsonb `data` and the smallint `version`.
 *
 * The `data` column holds the DENORMALIZED AGGREGATE state (like reaction_summary),
 * the exact shape the renderer and the `extension.updated` broadcast carry:
 *
 *   { tallies: { <optionId>: <count> }, totalVotes: <int> }
 *
 * The individual ballots live in the sibling `chatom_poll_votes` table (PollVote);
 * PollHandler recomputes this aggregate from those rows on every vote. The table is
 * created by this package's migration through the immutable poll baseline step,
 * so the column shape never drifts from the shared stateful-extension schema.
 *
 * @property string $message_id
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
final class PollExtension extends Model
{
    use HasChatomKey;

    /**
     * The default-space poll instance table. A multi-space deployment resolves its
     * physical name through that space's table map / prefix instead; a single-space
     * package pins one default-space name here, like CounterExtension.
     */
    private ?SchemaSpace $schemaSpace = null;

    public const string LOGICAL = 'polls';

    public static function forSpace(SchemaSpace $space): static
    {
        $model = new self;
        $model->schemaSpace = $space;
        $model->setConnection($space->connection);
        $model->setTable($space->table(self::LOGICAL));
        $model->setIncrementing($space->idStrategy->value === 'bigint');
        $model->setKeyType($model->getIncrementing() ? 'int' : 'string');

        return $model;
    }

    public function newInstance($attributes = [], $exists = false): static
    {
        $model = parent::newInstance($attributes, $exists);
        $model->schemaSpace = $this->schemaSpace;
        $model->setKeyType($this->getKeyType());
        $model->setIncrementing($this->getIncrementing());

        return $model;
    }

    public function chatomSpaceId(): string
    {
        return ($this->schemaSpace ?? resolve(SchemaSpaceResolver::class)->resolve())->id;
    }

    protected function chatomIdStrategyKey(): string
    {
        return $this->schemaSpace?->idStrategy->value ?? resolve(IdStrategySettings::class)->default->value;
    }

    public function getConnectionName(): string
    {
        return match (true) {
            $this->connection instanceof BackedEnum => (string) $this->connection->value,
            $this->connection instanceof UnitEnum => $this->connection->name,
            default => $this->connection,
        } ?? ($this->schemaSpace ?? resolve(SchemaSpaceResolver::class)->resolve())->connection;
    }

    protected function newRelatedInstance($class): Model
    {
        $requestedClass = $class;

        if ($class === PollVote::class || $class === PollExtension::class) {
            $model = $class::forSpace($this->schemaSpace ?? resolve(SchemaSpaceResolver::class)->resolve());
            assert($model instanceof $requestedClass);

            return $model;
        }
        $model = parent::newRelatedInstance($class);

        if ($model instanceof Message) {
            $space = $this->schemaSpace ?? resolve(SchemaSpaceResolver::class)->resolve();
            $model->setConnection($space->connection);
            $model->setTable($space->table('messages'));
        }

        return $model;
    }

    public function schemaSpace(): SchemaSpace
    {
        return $this->schemaSpace ?? resolve(SchemaSpaceResolver::class)->resolve();
    }

    protected $guarded = [];

    public function getTable(): string
    {
        return $this->table ?? ($this->schemaSpace ?? resolve(SchemaSpaceResolver::class)->resolve())->table(self::LOGICAL);
    }

    /**
     * @deprecated Host-only relation. Poll configuration comes from the action MessageSnapshot.
     *
     * @return BelongsTo<Message, $this>
     */
    public function message(): BelongsTo
    {
        $definitions = resolve(SpaceDefinitions::class);
        $space = SpaceId::from($this->schemaSpace()->id);
        /** @var class-string<Message> $related */
        $related = $definitions->has($space)
            ? $definitions->get($space)->model('message')
            : self::chatomSettings(StorageSettings::class)->model('message');

        return $this->belongsTo(related: $related, foreignKey: 'message_id');
    }

    /**
     * The individual ballots cast for this poll instance — the rows PollHandler
     * upserts and recomputes the `data` aggregate from.
     *
     * @return HasMany<PollVote, $this>
     */
    public function votes(): HasMany
    {
        return $this->hasMany(related: PollVote::class, foreignKey: 'poll_instance_id', localKey: 'id');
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
