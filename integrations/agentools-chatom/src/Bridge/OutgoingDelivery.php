<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\DestinationReceipt;
use AgenTools\Chatom\Data\SourceReference;
use Chatom\Messages\Contracts\Messages;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Throwable;

/** Stateless destination adapter. Scheduling, response persistence and delivery state stay with AgenTools. */
final readonly class OutgoingDelivery
{
    public function __construct(private Messages $messages, private OwnerDeliveryGate $owner, private BridgeAccess $access) {}

    public function deliver(DeliveryIntent $intent, string $fence): DestinationReceipt
    {
        $this->owner->assertCurrent($intent, $fence);
        $this->access->assertSource($intent->tenant, $intent->input->origin, $intent->space, $intent->response->assistant,
            $intent->input->source, $intent->input->revision);

        try {
            $result = $this->messages->send($intent->command($fence));
        } catch (ReceiptConflictException) {
            throw new BridgeFailure('DELIVERY_PAYLOAD_CONFLICT');
        } catch (Throwable) {
            // send can throw AFTER destination commit. Even cancellation/not-found must not claim no effect here.
            throw new BridgeFailure('DELIVERY_UNKNOWN');
        }

        return new DestinationReceipt($intent->key(), $intent->hash(), SourceReference::fromArray([
            'owner' => 'chatom', 'id' => $result->message->id->value, 'channel_id' => $intent->destination->value]), $result->receipt);
    }
}
