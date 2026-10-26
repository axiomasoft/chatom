<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Illuminate\Support\Str;

final class PortRows
{
    public static function channel(string $name = 'private'): Channel
    {
        return Channel::query()->create([
            'id' => (string) Str::uuid(), 'type' => 'messaging', 'name' => $name,
            'created_by_type' => 'user', 'created_by_id' => 'owner', 'last_message_at' => now(),
        ]);
    }

    public static function seat(Channel $channel, string $actor = 'reader', string $role = 'member'): ChannelMember
    {
        return ChannelMember::query()->create([
            'id' => (string) Str::uuid(), 'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => $actor, 'channel_role' => $role, 'joined_at' => now(),
        ]);
    }

    public static function message(Channel $channel, string $status = 'sent', ?int $position = null, ?string $createdAt = null): Message
    {
        return Message::query()->create([
            'id' => (string) Str::uuid(), 'channel_id' => $channel->getKey(),
            'sender_type' => 'user', 'sender_id' => 'writer', 'type' => 'regular',
            'status' => $status, 'body' => $status,
            'position' => $position ?? ((int) Message::withTrashed()->where('channel_id', $channel->getKey())->max('position') + 1),
            'position_source' => 'commit',
            'created_at' => $createdAt ?? '2026-01-01 00:00:00',
        ]);
    }

    public static function viewer(string $id = 'reader'): ActorRef
    {
        return ActorRef::of('user', $id);
    }
}
