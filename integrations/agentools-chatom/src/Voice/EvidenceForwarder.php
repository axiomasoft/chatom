<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Voice;

use AgenTools\Chatom\Bridge\BridgeAccess;
use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Data\DeliveryIntent;
use Throwable;

/** Explicit invocation by the owner scheduler, no new relay/store or public metadata. */
final readonly class EvidenceForwarder
{
    public function __construct(private EvidenceOwner $owner, private EvidenceConsumer $consumer,
        private OwnerDeliveryGate $delivery, private BridgeAccess $access) {}

    public function forward(DeliveryIntent $intent, DeliveryEvidence $evidence, string $fence): void
    {
        if ($evidence->intentKey !== $intent->key() || $evidence->intentHash !== $intent->hash()) {
            throw new BridgeFailure('EVIDENCE_BINDING_INVALID');
        }
        $this->delivery->assertCurrent($intent, $fence);
        $this->owner->assertCurrent($intent, $evidence, $fence);
        $this->access->assertSource($intent->tenant, $intent->input->origin, $intent->space,
            $intent->response->assistant, $intent->input->source, $intent->input->revision);

        try {
            $hash = $this->consumer->accept($intent->input, $evidence, $fence);
        } catch (Throwable) {
            throw new BridgeFailure('EVIDENCE_UNKNOWN');
        }

        if ($hash !== $evidence->hash()) {
            throw new BridgeFailure('EVIDENCE_UNKNOWN');
        }
    }
}
