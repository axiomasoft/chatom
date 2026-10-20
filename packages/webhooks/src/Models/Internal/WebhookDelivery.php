<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Models\Internal;

use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A single delivery attempt of an event to a webhook endpoint, with retry
 * bookkeeping.
 *
 * @property string|null $lease_token
 * @property Carbon|null $lease_expires_at
 * @property string $endpoint_id
 * @property string|null $event_id
 * @property string|null $destination_revision
 * @property string|null $failure_class
 * @property string $event
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int $attempts
 * @property Carbon|null $next_retry_at
 * @property string|null $last_error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
class WebhookDelivery extends Model
{
    use HasChatomKey;

    protected $guarded = [];

    public function getTable(): string
    {
        return $this->table ?? static::chatomSettings(StorageSettings::class)->table('webhook_deliveries');
    }

    /** Id strategy of the space WebhookStorage bound this row to; null keeps the global default of the default space. */
    private ?string $spaceKeys = null;

    /**
     * @internal WebhookStorage only: the key follows the id strategy of the space that owns the table, so a bigint space
     * reads and writes auto-increment keys and a string space generates its own.
     */
    public function followSpaceKeys(string $strategy): static
    {
        $this->spaceKeys = $strategy;
        $this->setKeyType($strategy === 'bigint' ? 'int' : 'string');
        $this->setIncrementing($strategy === 'bigint');

        return $this;
    }

    /** @param  array<string, mixed>  $attributes */
    public function newInstance($attributes = [], $exists = false): static
    {
        $model = parent::newInstance($attributes, $exists);

        return $this->spaceKeys === null ? $model : $model->followSpaceKeys($this->spaceKeys);
    }

    protected function chatomIdStrategyKey(): string
    {
        return $this->spaceKeys ?? static::chatomSettings(IdStrategySettings::class)->default->value;
    }

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        /** @var class-string<WebhookEndpoint> $related */
        $related = static::chatomSettings(StorageSettings::class)->model('webhook_endpoint');

        return $this->belongsTo(related: $related, foreignKey: 'endpoint_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'next_retry_at' => 'datetime',
        ];
    }
}
