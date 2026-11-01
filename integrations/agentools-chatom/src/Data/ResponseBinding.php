<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

/** Programmatic transcript attestation only; not an OwnerDeliveryGate claim or fence.
 * Durable scheduling must use OutgoingDelivery, never this bare binding after a rejected claim.
 * Deliberately has no HTTP deserializer or public metadata representation.
 */
final readonly class ResponseBinding
{
    public const string KEY = 'agentools.response';

    public function __construct(public ResponseIdentity $identity) {}
}
