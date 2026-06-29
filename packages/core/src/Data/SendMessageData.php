<?php

declare(strict_types=1);

namespace Chatom\Data;

use Chatom\Contracts\Chatable;
use Chatom\Enums\MessageType;

/**
 * Command describing a message to send. The single input shape for the send
 * pipeline; the sender is a Chatable object (not an id) so participants of any
 * model resolve uniformly.
 */
final readonly class SendMessageData
{
    /**
     * @param  array<int, AttachmentData>  $attachments
     * @param  array<string, mixed>  $extraData
     * @param  array<int, string|int>  $mentions  durable mention targets (Chatable ids)
     */
    public function __construct(
        public string $channelId,
        public Chatable $sender,
        public string $body,
        public MessageType $type = MessageType::Regular,
        public ?string $panel = null,
        public ?string $replyToId = null,
        public ?string $parentId = null,
        public array $attachments = [],
        public array $extraData = [],
        public ?string $clientMessageId = null,
        public array $mentions = [],
        public bool $silent = false,
    ) {}
}
