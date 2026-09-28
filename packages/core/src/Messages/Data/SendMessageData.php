<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Documents\ChatomDocument;
use Chatom\Messages\Enums\MessageType;

/**
 * Command describing a message to send. The single input shape for the send
 * pipeline; the sender is a Chatable object (not an id) so participants of any
 * model resolve uniformly.
 *
 * The canonical body is the `content` JSON document (Q5). `body` is the
 * server-derived plaintext projection — a caller may still pass a plain string
 * (back-compat) and the pipeline wraps it into a single-paragraph document.
 */
final readonly class SendMessageData
{
    /**
     * @var list<string>
     */
    public array $mentions;

    /**
     * @param  string  $body  plaintext: the caller's plain-string body on input,
     *                        and the document's derived plaintext after ValidateContent
     * @param  ChatomDocument|null  $content  the canonical document; null on a
     *                                        plain-string send (wrapped by the pipeline)
     * @param  array<string, list<object>>  $contributions
     * @param  array<string, mixed>  $extraData
     * @param  array<int, string|int>  $mentions  durable mention targets (Chatable ids); stored as strings
     */
    public function __construct(
        public string $channelId,
        public Chatable $sender,
        public string $body,
        public ?ChatomDocument $content = null,
        public MessageType $type = MessageType::Regular,
        public ?string $panel = null,
        public ?string $replyToId = null,
        public ?string $parentId = null,
        public array $contributions = [],
        public array $extraData = [],
        public ?string $clientMessageId = null,
        array $mentions = [],
        public bool $silent = false,
    ) {
        $this->mentions = array_values(array_map(
            static fn (string|int $id): string => (string) $id,
            $mentions,
        ));
    }

    public function hasContributions(): bool
    {
        return array_any($this->contributions, fn ($items): bool => $items !== []);
    }

    /**
     * An immutable copy with the given fields overridden. Pipes that enrich the
     * command (ValidateContent setting the canonical content and deriving the
     * plaintext body, ParseMentions filling mentions) return a fresh DTO via this
     * helper rather than mutating the readonly original — the pipeline then
     * carries the enriched copy forward.
     *
     * @param  array<int, string|int>|null  $mentions
     */
    public function with(
        ?string $body = null,
        ?ChatomDocument $content = null,
        ?array $mentions = null,
    ): self {
        return new self(
            channelId: $this->channelId,
            sender: $this->sender,
            body: $body ?? $this->body,
            content: $content ?? $this->content,
            type: $this->type,
            panel: $this->panel,
            replyToId: $this->replyToId,
            parentId: $this->parentId,
            contributions: $this->contributions,
            extraData: $this->extraData,
            clientMessageId: $this->clientMessageId,
            mentions: $mentions ?? $this->mentions,
            silent: $this->silent,
        );
    }
}
