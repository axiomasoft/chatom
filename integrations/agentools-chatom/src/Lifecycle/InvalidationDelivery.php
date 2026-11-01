<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Lifecycle;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeScope;
use AgenTools\Chatom\Contracts\SourceInvalidator;
use AgenTools\Chatom\Data\SourceInvalidation;
use AgenTools\Chatom\Nodes\Shape;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Spaces\Contracts\SpaceTransactions;

final readonly class InvalidationDelivery implements DeliveryHandler
{
    public function __construct(private SourceInvalidator $owner, private SourceLifecycle $state,
        private BridgeScope $scope, private SpaceTransactions $transactions) {}

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        $intent = SourceInvalidation::fromArray($delivery->payload);
        $this->scope->assert($intent->tenant, $intent->origin, $intent->space);

        if ($delivery->key !== SourceLifecycle::DELIVERY || $delivery->version !== 1 || $delivery->destinationKey !== $intent->key()
            || $delivery->space->value !== $intent->origin->value
            || ! in_array($delivery->sourceEventId, [$intent->dispatchEventId(), $intent->eventId], true)) {
            return DeliveryResult::permanentFailure('INVALIDATION_INVALID');
        }
        $query = $this->state->rows($intent->origin, 'agentools_cleanup_receipts')->where('dispatch_key', $intent->key());

        if (($existing = (clone $query)->first()) !== null) {
            if (! is_string($existing->payload_hash) || ! hash_equals($intent->hash(), $existing->payload_hash)) {
                throw new BridgeFailure('INVALIDATION_PAYLOAD_CONFLICT');
            }

            return DeliveryResult::succeeded();
        }
        // This is intentionally outside the Chatom transaction. It must not claim distributed atomicity.
        $receipt = $this->owner->invalidate($intent);
        $this->scope->assert($intent->tenant, $intent->origin, $intent->space);

        if ($receipt->key !== $intent->key() || ! hash_equals($intent->hash(), $receipt->hash)
            || ! $receipt->closed || ! $receipt->completed || $receipt->watermark < $intent->watermark || $receipt->receiptRef === '' || strlen($receipt->receiptRef) > 191) {
            throw new BridgeFailure('INVALIDATION_ACK_INVALID');
        }
        Shape::id($receipt->receiptRef);
        $this->transactions->run($intent->origin, function () use ($intent, $receipt, $query): void {
            $this->state->rows($intent->origin, 'agentools_cleanup_receipts')->insertOrIgnore([
                'dispatch_key' => $intent->key(), 'payload_hash' => $intent->hash(), 'receipt_ref' => $receipt->receiptRef]);
            $stored = $query->lockForUpdate()->sole();

            if (! is_string($stored->payload_hash) || ! hash_equals($intent->hash(), $stored->payload_hash)) {
                throw new BridgeFailure('INVALIDATION_PAYLOAD_CONFLICT');
            }
        });

        return DeliveryResult::succeeded();
    }
}
