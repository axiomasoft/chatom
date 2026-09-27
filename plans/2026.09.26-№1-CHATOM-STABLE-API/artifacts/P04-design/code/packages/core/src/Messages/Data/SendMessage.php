<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Api;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Messages\Enums\MessageType;
use Chatom\Spaces\Data\SpaceId;

/**
 * Command: post a message. Invariants are checked here, so an instance is always sendable in shape;
 * authorization, limits and idempotency are the operation's job.
 */
#[Api(since: '1.0')]
final readonly class SendMessage
{
    /**
     * @param  array<string, mixed>  $extraData
     * @param  array<string, list<object>>  $contributions  plugin-contributed payloads keyed by contribution key
     */
    public function __construct(
        public ChannelId $channel,
        public ActorRef $sender,
        public MessageDocument $content,
        public ?SpaceId $space = null,
        public ?string $clientMessageId = null,
        public bool $silent = false,
        public ?MessageId $replyTo = null,
        public ?MessageId $parent = null,
        public MessageType $type = MessageType::Regular,
        public array $extraData = [],
        public array $contributions = [],
    ) {
        if ($clientMessageId !== null && ($clientMessageId === '' || strlen($clientMessageId) > 128)) {
            throw InvalidCommandException::field(self::class, 'clientMessageId', 'must be 1..128 bytes');
        }
    }

    public static function text(ChannelId $channel, ActorRef $sender, string $body, ?SpaceId $space = null): self
    {
        return new self(channel: $channel, sender: $sender, content: MessageDocument::fromPlainText($body), space: $space);
    }

    public function withClientMessageId(string $clientMessageId): self
    {
        return new self(
            channel: $this->channel, sender: $this->sender, content: $this->content, space: $this->space,
            clientMessageId: $clientMessageId, silent: $this->silent, replyTo: $this->replyTo, parent: $this->parent,
            type: $this->type, extraData: $this->extraData, contributions: $this->contributions,
        );
    }
}
