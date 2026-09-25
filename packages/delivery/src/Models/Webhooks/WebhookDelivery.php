<?php

declare(strict_types=1);

namespace Chatom\Models\Webhooks;

use Chatom\Models\Concerns\HasChatomKey;
use Chatom\Support\Config;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A single delivery attempt of an event to a webhook endpoint, with retry
 * bookkeeping.
 *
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
        return $this->table ?? Config::table('webhook_deliveries');
    }

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        /** @var class-string<WebhookEndpoint> $related */
        $related = Config::model('webhook_endpoint');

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
