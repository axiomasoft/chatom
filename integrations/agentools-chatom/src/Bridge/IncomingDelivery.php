<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Data\IncomingInput;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;

final readonly class IncomingDelivery implements DeliveryHandler
{
    public function __construct(
        private IncomingInbox $inbox,
        private BridgeAccess $access,
        private MessageSnapshotReader $messages,
        private ActorDirectory $actors,
        private AgentRouteGuard $routeGuard,
    ) {}

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        try {
            $input = IncomingInput::fromArray($delivery->payload);

            if ($delivery->key !== IncomingConsumer::KEY
                || $delivery->version !== IncomingInput::VERSION_CURRENT
                || $delivery->version !== $input->version
                || $delivery->space->value !== $input->origin->value
                || $delivery->sourceEventId !== $input->eventId
                || $delivery->destinationKey !== $input->transportKey()) {
                throw new BridgeFailure('INPUT_INVALID');
            }
            $this->access->assertSource($input->tenant, $input->origin, $input->space, $input->target->assistant, $input->source, $input->revision);

            // Revalidate authoritative actor kind and trusted bot depth before inbox acceptance.
            $message = $this->messages->find($input->origin, MessageId::from($input->source->id));
            if (! $message instanceof MessageSnapshot
                || $message->channel->value !== $input->source->channelId()
                || $message->revision !== $input->revision) {
                throw new BridgeFailure('SOURCE_SUPERSEDED');
            }

            if ($this->routeGuard->isSourceSuppressedByBotPolicy($input->origin, $message, $this->actors)) {
                throw new BridgeFailure('BOT_SOURCE_SUPPRESSED');
            }

            $accepted = $this->inbox->accept($input);

            if ($accepted->key !== $input->key()
                || ! hash_equals($input->hash(), $accepted->hash)
                || $accepted->receiptRef === ''
                || $accepted->turnRef === '') {
                throw new BridgeFailure('OWNER_ACK_INVALID');
            }

            return DeliveryResult::succeeded();
        } catch (NodePayloadException) {
            return DeliveryResult::permanentFailure('INPUT_INVALID');
        } catch (BridgeFailure $failure) {
            return match ($failure->reason) {
                'SOURCE_UNAVAILABLE', 'SOURCE_SUPERSEDED', 'ASSISTANT_UNAVAILABLE', 'BRIDGE_SCOPE_CHANGED', 'BOT_SOURCE_SUPPRESSED' => DeliveryResult::cancelled($failure->reason),
                'INPUT_INVALID', 'INPUT_PAYLOAD_CONFLICT' => DeliveryResult::permanentFailure($failure->reason),
                default => throw $failure, // Core retry budget and content-free exception diagnostic.
            };
        }
    }
}
