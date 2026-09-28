<?php

declare(strict_types=1);

namespace Chatom\Mentions\Internal\Views;

use Chatom\Actors\Internal\Services\ActorRefs;
use Chatom\Channels\Data\ChannelId;
use Chatom\Mentions\Data\MentionView;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Data\MessageId;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class MentionViewMapper
{
    public function __construct(private ActorRefs $actors) {}

    public function map(Mention $mention): MentionView
    {
        $message = $mention->message;
        $createdAt = $mention->getAttribute('created_at');

        return new MentionView(
            message: MessageId::from($mention->getAttribute('message_id')),
            channel: ChannelId::from($message->getAttribute('channel_id')),
            mentioned: $this->actors->fromStoredId($mention->getAttribute('user_id')),
            createdAt: $createdAt instanceof DateTimeInterface
                ? DateTimeImmutable::createFromInterface($createdAt)
                : new DateTimeImmutable('@0'),
        );
    }
}
