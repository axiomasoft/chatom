<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Models\Internal;

use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A subscriber endpoint receiving signed webhook deliveries for the events it
 * is subscribed to.
 *
 * @property string|null $space
 * @property string|null $storage_connection
 * @property string $url
 * @property array<int, string> $events
 * @property list<string>|null $data_allowlist
 * @property list<string>|null $scope_allowlist
 * @property string $signing_secret
 * @property string|null $previous_signing_secret
 * @property int $secret_version
 * @property int|null $previous_secret_version
 * @property bool $is_active
 * @property int $revision
 * @property string|null $delivery_scope
 * @property bool $allow_cross_scope
 * @property string|null $egress_profile
 * @property Carbon|null $revoked_at
 * @property Carbon|null $previous_secret_expires_at
 * @property Carbon|null $last_triggered_at
 * @property int $failure_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
class WebhookEndpoint extends Model
{
    use HasChatomKey;

    protected $guarded = [];

    protected $hidden = [
        'signing_secret',
        'previous_signing_secret',
    ];

    public function getTable(): string
    {
        return $this->table ?? static::chatomSettings(StorageSettings::class)->table('webhook_endpoints');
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
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        /** @var class-string<WebhookDelivery> $related */
        $related = static::chatomSettings(StorageSettings::class)->model('webhook_delivery');

        return $this->hasMany(related: $related, foreignKey: 'endpoint_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'events' => 'array',
            'data_allowlist' => 'array',
            'scope_allowlist' => 'array',
            'signing_secret' => 'encrypted',
            'previous_signing_secret' => 'encrypted',
            'is_active' => 'boolean',
            'allow_cross_scope' => 'boolean',
            'egress_profile' => 'string',
            'revision' => 'integer',
            'secret_version' => 'integer',
            'previous_secret_version' => 'integer',
            'failure_count' => 'integer',
            'last_triggered_at' => 'datetime',
            'revoked_at' => 'datetime',
            'previous_secret_expires_at' => 'datetime',
        ];
    }
}
