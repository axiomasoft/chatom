<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Compatibility;

use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Messages\Contracts\MessagePurgeMemberV2;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use LogicException;
use Packman\Attributes\Internal;

/** Adapts external-host purge hooks to the value-only owner protocol. */
#[Internal]
final readonly class LegacyHostPurgeAdapter implements MessagePurgeMemberV2
{
    public function __construct(private MessagePurgeMember $legacy) {}

    /** @return class-string */
    public static function contract(): string
    {
        return MessagePurgeMember::class;
    }

    public function blocksPurge(SpaceId $space, MessageId $message): bool
    {
        return $this->legacy->blocksPurge(resolve(SpaceDefinitions::class)->get($space), $message->value);
    }

    public function purge(SpaceId $space, MessageSnapshot $message): void
    {
        $row = resolve(MessageRepository::class)->findWithTrashed($message->id->value, $space->value)
            ?? throw new LogicException('Legacy purge requires the stored message.');
        $this->legacy->purge(resolve(SpaceDefinitions::class)->get($space), $row);
    }

    public static function wrap(object $member): MessagePurgeMemberV2
    {
        return $member instanceof MessagePurgeMember ? new self($member)
            : throw new LogicException('Invalid legacy host purge hook.');
    }
}
