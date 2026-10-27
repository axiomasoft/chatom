<?php

declare(strict_types=1);

namespace Chatom\Events;

use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Spaces\Data\SpaceId;

/** One currently authorized recipient; the handler must deduplicate the stable idempotency key. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class EventDelivery
{
    /** @var array<string, mixed> */
    public array $envelope;

    /** @param array<string, mixed> $envelope */
    public function __construct(
        public EventId $eventId,
        public SpaceId $space,
        public ActorRef $recipient,
        public string $idempotencyKey,
        array $envelope,
    ) {
        $this->envelope = ImmutableJson::object($envelope);
    }
}
