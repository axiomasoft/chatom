<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Files;

use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;

/** Default-space rows for the message files tests. */
final class MessageRows
{
    public static function message(string $id = 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb', string $channelId = 'cccccccc-cccc-7ccc-cccc-cccccccccccc'): Message
    {
        $channel = Channel::query()->find($channelId) ?? Channel::query()->create([
            'id' => $channelId, 'type' => 'messaging',
            'created_by_type' => 'user', 'created_by_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
        ]);

        return Message::query()->create([
            'id' => $id, 'channel_id' => $channel->getKey(),
            'sender_type' => 'user', 'sender_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
            'type' => 'regular', 'status' => 'sent', 'body' => 'with files',
        ]);
    }
}
