<?php

declare(strict_types=1);

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Models\Members\ChannelMember;

final class AtomicityFailurePipe implements MessagePipe
{
    public static bool $armed = false;

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if (self::$armed) {
            throw new RuntimeException('forced-send-failure');
        }

        return $next($data);
    }
}

final class RemoveSenderAfterPreflightPipe implements MessagePipe
{
    public function handle(SendMessageData $data, Closure $next): mixed
    {
        ChannelMember::query()
            ->where('channel_id', $data->channelId)
            ->where('user_id', $data->sender->getChatomId())
            ->update(['left_at' => now()]);

        return $next($data);
    }
}
