<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Views;

use ArrayObject;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Models\Channel;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use DateTimeImmutable;
use DateTimeInterface;

final class ChannelViewMapper
{
    public function map(Channel $channel, Space $space): ChannelView
    {
        return new ChannelView(
            id: ChannelId::from($channel->getKey()),
            space: SpaceId::from($space->getId()),
            type: (string) $channel->getAttribute('type'),
            name: $this->nullableString($channel->getAttribute('name')),
            title: $this->nullableString($channel->getAttribute('title')),
            frozen: (bool) $channel->getAttribute('frozen'),
            revision: (int) $channel->getAttribute('revision'),
            memberCount: (int) $channel->getAttribute('member_count'),
            settings: $this->array($channel->getAttribute('settings')),
            extraData: $this->array($channel->getAttribute('extra_data')),
            lastMessageAt: $this->date($channel->getAttribute('last_message_at')),
            archivedAt: $this->date($channel->getAttribute('archived_at')),
            lockedAt: $this->date($channel->getAttribute('locked_at')),
            createdAt: $this->date($channel->getAttribute('created_at')) ?? new DateTimeImmutable('@0'),
            updatedAt: $this->date($channel->getAttribute('updated_at')) ?? new DateTimeImmutable('@0'),
        );
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        return $value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : null;
    }

    /** @return array<string, mixed>|null */
    private function array(mixed $value): ?array
    {
        return $value instanceof ArrayObject ? $value->getArrayCopy() : (is_array($value) ? $value : null);
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
