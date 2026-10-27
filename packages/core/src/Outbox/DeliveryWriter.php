<?php

declare(strict_types=1);

namespace Chatom\Outbox;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\Exceptions\DeliveryIntentConflict;
use Chatom\Outbox\Internal\DeliveryRows;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;

/** Durable staging only: no handler resolution, transport, queue or filesystem work. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class DeliveryWriter
{
    private PluginContributions $contributions;

    public function __construct(
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
        private TenantContext $tenants,
        Container $container,
    ) {
        $this->contributions = Values::makeAs($container, PluginContributions::class, PluginContributions::class);
    }

    /**
     * Requires an already active transaction on this space's connection, including host outer transactions.
     * Payload is self-contained JSON with version, destination_revision and audience_policy metadata.
     * The latter two are stable semantic IDs, never credentials or a definitions/configuration digest.
     *
     * @param  array<string, mixed>  $payload
     */
    public function stage(SpaceId $space, DeliverySource $source, string $consumerKey, string $destinationKey, array $payload): DeliveryId
    {
        $row = (new DeliveryRows($this->transactions, $this->spaces, $this->contributions, $this->tenants))->prepare($space, $source, $consumerKey, $destinationKey, $payload);
        $table = $this->transactions->connection($space)->table(DeliveryStorage::table($this->spaces, $space));

        if ($table->insertOrIgnore($row) === 1) {
            return DeliveryId::from(Values::string($row['delivery_id']));
        }
        $existing = $table->where('source_kind', $source->kind->value)->where('source_id', $source->sourceId)
            ->where('consumer_key', $consumerKey)->where('destination_key', $destinationKey)->lockForUpdate()->first();

        if ($existing === null || ! hash_equals(Values::string($existing->content_hash), Values::string($row['content_hash']))) {
            throw new DeliveryIntentConflict;
        }

        return DeliveryId::from(Values::string($existing->delivery_id));
    }
}
