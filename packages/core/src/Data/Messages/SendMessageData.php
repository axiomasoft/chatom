<?php

declare(strict_types=1);

namespace Chatom\Data\Messages;

use Chatom\Contracts\Chatable;
use Chatom\Data\Attachments\AttachmentData;
use Chatom\Enums\Messages\MessageType;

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

    /**
     * An immutable copy with the given fields overridden. Pipes that enrich the
     * command (NormalizeContent rewriting the body, ParseMentions filling
     * mentions) return a fresh DTO via this helper rather than mutating the
     * readonly original — the pipeline then carries the enriched copy forward.
     *
     * @param  array<int, string|int>|null  $mentions
     */
    public function with(
        ?string $body = null,
        ?array $mentions = null,
    ): self {
        return new self(
            channelId: $this->channelId,
            sender: $this->sender,
            body: $body ?? $this->body,
            type: $this->type,
            panel: $this->panel,
            replyToId: $this->replyToId,
            parentId: $this->parentId,
            attachments: $this->attachments,
            extraData: $this->extraData,
            clientMessageId: $this->clientMessageId,
            mentions: $mentions ?? $this->mentions,
            silent: $this->silent,
        );
    }
}
