<?php

declare(strict_types=1);

namespace Chatom\Models\Webhooks;

use Chatom\Models\Concerns\HasChatomKey;
use Chatom\Support\Config;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A subscriber endpoint receiving signed webhook deliveries for the events it
 * is subscribed to.
 *
 * @property string $url
 * @property array<int, string> $events
 * @property string $signing_secret
 * @property bool $is_active
 * @property Carbon|null $last_triggered_at
 * @property int $failure_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
class WebhookEndpoint extends Model
{
    use HasChatomKey;

    protected $guarded = [];

    public function getTable(): string
    {
        return Config::table('webhook_endpoints');
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        /** @var class-string<WebhookDelivery> $related */
        $related = Config::model('webhook_delivery');

        return $this->hasMany(related: $related, foreignKey: 'endpoint_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'events' => 'array',
            'is_active' => 'boolean',
            'last_triggered_at' => 'datetime',
            'failure_count' => 'integer',
        ];
    }
}
