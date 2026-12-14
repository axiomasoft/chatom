<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Data\InboxAcceptance;
use AgenTools\Chatom\Data\IncomingInput;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Closure;

final readonly class IncomingDelivery implements DeliveryHandler
{
    public const string LEGACY_RECONCILER_BINDING = 'agentools.chatom.legacy_receipt_lookup';

    /**
     * @param  (Closure(IncomingInput): ?InboxAcceptance)|null  $legacyReceiptLookup
     */
    public function __construct(
        private IncomingInbox $inbox,
        private BridgeAccess $access,
        private MessageSnapshotReader $messages,
        private ActorDirectory $actors,
        private AgentRouteGuard $routeGuard,
        private ?Closure $legacyReceiptLookup = null,
    ) {}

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

            // Revalidate authoritative actor kind and trusted bot depth before inbox acceptance
            // (prevents pre-deploy queued custom-agent v1 deliveries from bypassing bot suppression).
            $message = $this->messages->find($input->origin, MessageId::from($input->source->id));
            if (! $message instanceof MessageSnapshot
                || $message->channel->value !== $input->source->channelId()
                || $message->revision !== $input->revision) {
                throw new BridgeFailure('SOURCE_SUPERSEDED');
            }

            if ($this->routeGuard->isSourceSuppressedByBotPolicy($input->origin, $message, $this->actors)) {
                throw new BridgeFailure('BOT_SOURCE_SUPPRESSED');
            }

            // For pre-deploy v1 deliveries, reconcile any previously committed legacy owner receipt
            // before admitting the canonical message-UUID identity (prevents duplicate Turns on lost ack).
            if ($input->version === IncomingInput::VERSION_LEGACY) {
                $legacyExisting = $this->lookupLegacyAcceptance($input);
                if ($legacyExisting instanceof InboxAcceptance) {
                    if ($legacyExisting->key !== $input->legacyKey()
                        || $legacyExisting->receiptRef === ''
                        || $legacyExisting->turnRef === '') {
                        throw new BridgeFailure('OWNER_ACK_INVALID');
                    }

                    if (! hash_equals($input->legacyHash(), $legacyExisting->hash)) {
                        throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
                    }

                    return DeliveryResult::succeeded();
                }
            }

            $accepted = $this->inbox->accept($input);

            $canonicalMatch = $accepted->key === $input->key() && hash_equals($input->hash(), $accepted->hash);
            $legacyMatch = $input->version === IncomingInput::VERSION_LEGACY
                && $accepted->key === $input->legacyKey()
                && hash_equals($input->legacyHash(), $accepted->hash);

            if ((! $canonicalMatch && ! $legacyMatch)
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

    /**
     * Authoritatively reconcile or exclude a pre-deploy v1 base-format owner acceptance.
     *
     * Distinguishes:
     * - InboxAcceptance: previously committed legacy receipt found (caller verifies key/hash and reuses Turn)
     * - null: authoritative lookup confirmed no legacy receipt exists (safe to admit canonical UUID identity)
     * - BridgeFailure('LEGACY_RECEIPT_RECONCILIATION_UNAVAILABLE'): no reconciliation capability is wired
     * - BridgeFailure('LEGACY_RECEIPT_LOOKUP_UNAVAILABLE'): transient lookup failure (retryable)
     */
    private function lookupLegacyAcceptance(IncomingInput $input): ?InboxAcceptance
    {
        if ($this->legacyReceiptLookup instanceof Closure) {
            try {
                $found = ($this->legacyReceiptLookup)($input);

                return $found instanceof InboxAcceptance ? $found : null;
            } catch (BridgeFailure $failure) {
                throw $failure;
            } catch (\Throwable) {
                throw new BridgeFailure('LEGACY_RECEIPT_LOOKUP_UNAVAILABLE');
            }
        }

        if (method_exists($this->inbox, 'findLegacyAcceptance')) {
            try {
                /** @var mixed $found */
                $found = $this->inbox->findLegacyAcceptance($input);

                return $found instanceof InboxAcceptance ? $found : null;
            } catch (BridgeFailure $failure) {
                throw $failure;
            } catch (\Throwable) {
                throw new BridgeFailure('LEGACY_RECEIPT_LOOKUP_UNAVAILABLE');
            }
        }

        // Prevent canonical admission of a v1 delivery until existing legacy acceptance can be reconciled or excluded.
        throw new BridgeFailure('LEGACY_RECEIPT_RECONCILIATION_UNAVAILABLE');
    }
}
