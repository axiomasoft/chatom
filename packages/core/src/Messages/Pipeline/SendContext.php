<?php

declare(strict_types=1);

namespace Chatom\Messages\Pipeline;

use Chatom\Attributes\Spi;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Pipeline\OperationSnapshot;
use RuntimeException;

/**
 * A per-send mutable holder threaded through the send pipeline alongside the
 * SendMessageInput command. The pipeline payload stays the immutable internal DTO
 * (so MessagePipe::handle keeps typing SendMessageInput); the persisted Message
 * is recorded here by PersistMessage so the side-effect pipes after the boundary
 * (Broadcast / Outbox / Notify) and the MessageService can read it.
 *
 * One instance per send, constructed by the runner and injected into pipe
 * constructors. Never a container singleton or `instance()` binding (D07).
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class SendContext
{
    private ?Message $message = null;

    private ?ReceiptCode $outcome = null;

    private ?string $deliveryIntentId = null;

    public function __construct(
        public readonly OperationSnapshot $operation,
    ) {}

    public function setMessage(Message $message): void
    {
        $this->message = $message;
    }

    /**
     * Whether PersistMessage has already stored the message (i.e. we are past
     * the boundary). Side-effect pipes guard on this to no-op pre-boundary.
     */
    public function hasMessage(): bool
    {
        return $this->message instanceof Message;
    }

    /**
     * The persisted message. Only valid after PersistMessage; calling it before
     * the boundary is a programming error.
     */
    public function message(): Message
    {
        return $this->message
            ?? throw new RuntimeException('No message has been persisted in this send context yet.');
    }

    public function setOutcome(ReceiptCode $outcome): void
    {
        $this->outcome = $outcome;
    }

    public function outcome(): ReceiptCode
    {
        return $this->outcome
            ?? throw new RuntimeException('No send outcome has been recorded in this send context yet.');
    }

    public function setDeliveryIntentId(string $deliveryIntentId): void
    {
        $this->deliveryIntentId = $deliveryIntentId;
    }

    public function deliveryIntentId(): ?string
    {
        return $this->deliveryIntentId;
    }
}
