<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Outbox\Data\DeliveryId;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use LogicException;

/** Internal fanout checkpoint storage. Payload, scope and content hash are never rewritten. */
final readonly class DeliveryProgress
{
    public function __construct(private SpaceTransactions $transactions, private SpaceDefinitions $spaces) {}

    /**
     * Caller must verify strict native-key cursor advancement in the same page transaction.
     * P3.9 supplies that protocol; P3.2 verifies advancement before settling continued().
     *
     * @param  array<string, mixed>  $progress
     */
    public function store(SpaceId $space, DeliveryId $deliveryId, string $leaseToken, array $progress): bool
    {
        $connection = $this->transactions->connection($space);

        if ($connection->transactionLevel() < 1 || ! $connection->getPdo()->inTransaction()) {
            throw new LogicException('DELIVERY_TRANSACTION_REQUIRED');
        }

        return $connection->table(DeliveryStorage::table($this->spaces, $space))
            ->where('delivery_id', $deliveryId->value)->where('originating_space', $space->value)
            ->where('consumer_key', 'core.push.fanout')->where('status', 'leased')
            ->where('lease_token', $leaseToken)->where('leased_until', '>', DeliveryClock::now($connection))
            ->whereNull('cancel_requested_at')
            ->update(['progress' => DeliveryJson::encode($progress), 'updated_at' => DeliveryClock::now($connection)]) === 1;
    }
}
