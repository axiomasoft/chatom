<?php

declare(strict_types=1);

namespace Chatom\Members\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Api;
use Chatom\Channels\Data\ChannelId;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Members\Enums\MemberRole;
use Chatom\Spaces\Data\SpaceId;

#[Api(since: '1.0')]
final readonly class ChangeMemberRole
{
    public function __construct(
        public ChannelId $channel,
        public ActorRef $member,
        public MemberRole $role,
        public ?int $expectedRevision = null,
        public ?ActorRef $actor = null,
        public ?SpaceId $space = null,
    ) {
        if ($expectedRevision !== null && $expectedRevision < 1) {
            throw InvalidCommandException::field(self::class, 'expectedRevision', 'must be positive');
        }
    }
}
