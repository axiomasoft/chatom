<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Data\IncomingInput;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;

final readonly class IncomingDelivery implements DeliveryHandler
{
    public function __construct(private IncomingInbox $inbox, private BridgeAccess $access) {}

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        try {
            $input = IncomingInput::fromArray($delivery->payload);

            if ($delivery->key !== IncomingConsumer::KEY
                || ! in_array($delivery->version, [IncomingInput::VERSION_LEGACY, IncomingInput::VERSION_CURRENT], true)
                || $delivery->version !== $input->version
                || $delivery->space->value !== $input->origin->value
                || $delivery->sourceEventId !== $input->eventId
                || $delivery->destinationKey !== $input->transportKey()) {
                throw new BridgeFailure('INPUT_INVALID');
            }
            $this->access->assertSource($input->tenant, $input->origin, $input->space, $input->target->assistant, $input->source, $input->revision);
            $accepted = $this->inbox->accept($input);

            if ($accepted->key !== $input->key() || ! hash_equals($input->hash(), $accepted->hash)
                || $accepted->receiptRef === '' || $accepted->turnRef === '') {
                throw new BridgeFailure('OWNER_ACK_INVALID');
            }

            return DeliveryResult::succeeded();
        } catch (NodePayloadException) {
            return DeliveryResult::permanentFailure('INPUT_INVALID');
        } catch (BridgeFailure $failure) {
            return match ($failure->reason) {
                'SOURCE_UNAVAILABLE', 'SOURCE_SUPERSEDED', 'ASSISTANT_UNAVAILABLE', 'BRIDGE_SCOPE_CHANGED' => DeliveryResult::cancelled($failure->reason),
                'INPUT_INVALID', 'INPUT_PAYLOAD_CONFLICT' => DeliveryResult::permanentFailure($failure->reason),
                default => throw $failure, // Core retry budget and content-free exception diagnostic.
            };
        }
    }
}
