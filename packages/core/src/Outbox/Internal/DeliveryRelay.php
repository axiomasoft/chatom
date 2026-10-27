<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Signals;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Throwable;

/** At-least-once transport. A lost acknowledgement can repeat the same idempotency key. */
final readonly class DeliveryRelay
{
    public function __construct(
        private DeliveryLeases $leases,
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
        private Container $container,
        private Signals $signals,
        private RelayTenant $tenants,
        private RelayHeartbeat $heartbeat,
        private PluginContributions $plugins,
    ) {}

    public function processSpace(SpaceId $space, int $limit, bool $allOrigins = false): int
    {
        $connection = $this->transactions->connection($space);

        if (! $connection->getSchemaBuilder()->hasTable(DeliveryStorage::table($this->spaces, $space))) {
            return 0;
        }
        $this->heartbeat->advertise($this->spaces->get($space), $this->plugins->graph()->deliveries);
        $this->leases->recover($space, $limit, $allOrigins);
        $this->leases->parkUnsupported($space, $limit, allOrigins: $allOrigins);

        if (! $this->leases->rows($space, $allOrigins)->where('status', 'pending')->exists()) {
            return 0;
        }
        DeliveryTimeout::assertAvailable();
        // Claim one at a time: the second lease never expires while the first handler is running.
        $processed = 0;
        for ($i = 0; $i < $limit; $i++) {
            $this->heartbeat->advertise($this->spaces->get($space), $this->plugins->graph()->deliveries);
            $claims = $this->leases->claim($space, allOrigins: $allOrigins);

            if ($claims === []) {
                break;
            }
            $this->dispatch($claims[0]);
            $processed++;
        }

        return $processed;
    }

    public function dispatch(DeliveryClaim $claim): bool
    {
        $fanout = $claim->record->key === 'core.push.fanout';

        if ($fanout) {
            $this->tenants->verify($claim->tenant);
            $connection = $this->transactions->connection($claim->record->space);

            if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
                throw new LogicException('DELIVERY_SEND_INSIDE_TRANSACTION');
            }
        }

        if (! $fanout && ! $this->leases->beforeSend($claim)) {
            return false;
        }
        DeliveryTimeout::assertAvailable();

        try {
            // Construction can perform host work: verify lease and cancellation again afterwards.
            $handler = $this->container->make($claim->definition->handler, in_array($claim->record->key, ['core.agent', 'core.push', 'core.push.fanout'], true) ? ['claim' => $claim] : []);

            if (! $handler instanceof DeliveryHandler || (! $fanout && ! $this->leases->beforeSend($claim))) {
                return false;
            }
            $result = DeliveryTimeout::run($claim->definition->timeoutSeconds, fn () => $handler->deliver($claim->record));
        } catch (Throwable) {
            $this->tenants->verify($claim->tenant);
            // Never persist exception messages, private bodies, credentials or stack arguments.
            $clock = $fanout ? $claim->renewalDeadline->modify('-'.($claim->definition->leaseSeconds * 2).' seconds')
                : DeliveryClock::read($this->transactions->connection($claim->record->space));
            $result = DeliveryResult::retry($clock, 'DELIVERY_HANDLER_EXCEPTION');
        }
        $settled = $this->leases->settle($claim, $result);

        if ($settled && ! $fanout) {
            $status = $this->leases->rows($claim->record->space)->where('delivery_id', $claim->record->deliveryId->value)->value('status');
            $this->signals->delivery(Values::string($status));
        }

        return $settled;
    }
}
