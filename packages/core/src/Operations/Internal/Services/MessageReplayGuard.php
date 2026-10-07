<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;

/**
 * Current visibility for a committed message.send replay (D09).
 *
 * Membership is checked before the resource is described, so a removed member
 * learns the same denial as a fresh send. A purged receipt is not_found and
 * does not free the key. A soft-deleted row is a content-free frame. This
 * method does not write.
 */
final readonly class MessageReplayGuard
{
    public function __construct(
        private SenderAuthorization $authorization,
    ) {}

    public function message(
        Space $space,
        Actor $actor,
        string $channelId,
        ?Message $message,
        IdempotencyReceipt $receipt,
    ): Message {
        $member = $this->authorization->memberOf(
            channelId: $channelId,
            userId: resolve(ActorDirectory::class)->refOf($actor),
            space: $space->getId(),
        );

        if (! $member instanceof ChannelMember) {
            throw NotAMemberException::forMessage(
                "Sender [{$actor->getChatomId()}] is not a member of channel [{$channelId}].",
            );
        }

        if (! $message instanceof Message || $receipt->retention === 'resource_purged') {
            throw MessageNotFoundException::forMessage('Message is not available.');
        }

        if (Values::string($message->getAttribute('channel_id')) !== $channelId) {
            throw MessageNotFoundException::forMessage('Message is not available.');
        }

        if ($message->trashed()) {
            return $this->withoutContent($message);
        }

        return $message;
    }

    private function withoutContent(Message $message): Message
    {
        $copy = $message->replicate();
        $copy->setAttribute($message->getKeyName(), $message->getKey());
        $copy->setAttribute('body', null);
        $copy->setAttribute('content', null);
        $copy->setAttribute('extra_data', null);
        $copy->setAttribute('reaction_summary', null);
        $copy->exists = true;
        $copy->syncOriginal();

        return $copy;
    }
}
