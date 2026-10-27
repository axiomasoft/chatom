<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Outbox\Data\DeliveryDefinition;
use Chatom\Outbox\Data\DeliveryRecord;
use DateTimeImmutable;

/** Internal fencing authority, never exposed in the transport record. */
final readonly class DeliveryClaim
{
    public function __construct(
        public DeliveryRecord $record,
        public string $token,
        public DeliveryDefinition $definition,
        public ?string $tenant,
        public DateTimeImmutable $renewalDeadline,
    ) {}
}
