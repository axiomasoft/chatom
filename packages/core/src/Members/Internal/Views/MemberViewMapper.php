<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Views;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Members\Data\MemberView;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\MessageId;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class MemberViewMapper
{
    public function __construct() {}

    public function map(ChannelMember $member): MemberView
    {
        $lastRead = $member->getAttribute('last_read_message_id');

        return new MemberView(
            channel: ChannelId::from($member->getAttribute('channel_id')),
            actor: ActorRef::of($member->getAttribute('user_type'), $member->getAttribute('user_id')),
            role: $member->channel_role,
            unreadCount: (int) $member->getAttribute('unread_count'),
            notifications: (bool) $member->getAttribute('notifications') ? 'all' : 'none',
            joinedAt: $this->date($member->getAttribute('joined_at')) ?? new DateTimeImmutable('@0'),
            leftAt: $this->date($member->getAttribute('left_at')),
            mutedUntil: $this->date($member->getAttribute('muted_until')),
            lastReadAt: $this->date($member->getAttribute('last_read_at')),
            lastReadMessage: is_string($lastRead) || is_int($lastRead) ? MessageId::from($lastRead) : null,
        );
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        return $value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : null;
    }
}
