<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Models;

use BackedEnum;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Messages\Models\Message;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Support\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * One ballot in a poll: a single (poll instance, voter, option) row in
 * `chatom_poll_votes`. The source of truth the aggregate tally is recomputed from —
 * exactly as ReactionService recomputes reaction_summary from the reaction rows.
 *
 * The unique key is (poll_instance_id, actor_id, option_id): one row per option per
 * voter, so a user MAY hold several rows on a multiselect poll (one per chosen
 * option), while single-select is enforced in PollHandler by clearing the voter's
 * prior rows before inserting the new one. Re-voting the SAME option toggles the row
 * off (multiselect) or is a no-op (single-select) — the transition-or-noop seam.
 *
 * @property string $poll_instance_id
 * @property string $actor_type
 * @property string $actor_id
 * @property string $option_id
 * @property Carbon|null $created_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
final class PollVote extends Model
{
    use HasChatomKey;

    private ?SchemaSpace $schemaSpace = null;

    public const string LOGICAL = 'poll_votes';

    public const UPDATED_AT = null;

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

    protected $guarded = [];

    public function getTable(): string
    {
        return $this->table ?? ($this->schemaSpace ?? resolve(SchemaSpaceResolver::class)->resolve())->table(self::LOGICAL);
    }

    /**
     * @return BelongsTo<PollExtension, $this>
     */
    public function poll(): BelongsTo
    {
        return $this->belongsTo(related: PollExtension::class, foreignKey: 'poll_instance_id', ownerKey: 'id');
    }
}
