<?php

declare(strict_types=1);

use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Internal\Data\SendMessageInput;

final class AtomicityFailurePipe implements MessagePipe
{
    public static bool $armed = false;

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);

        if (self::$armed) {
            throw new RuntimeException('forced-send-failure');
        }

        return $next($data);
    }
}

final class RemoveSenderAfterPreflightPipe implements MessagePipe
{
    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);
        ChannelMember::query()
            ->where('channel_id', $data->channelId)
            ->where('user_id', $data->sender->getChatomId())
            ->update(['left_at' => now()]);

        return $next($data);
    }
}
