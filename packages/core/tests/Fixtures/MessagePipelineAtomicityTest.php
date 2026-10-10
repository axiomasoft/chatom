<?php

declare(strict_types=1);

use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final class AtomicityFailureStage implements Stage
{
    public static bool $armed = false;

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        if (self::$armed) {
            throw new RuntimeException('forced-send-failure');
        }

    }
}

final class RemoveSenderAfterPreflightStage implements Stage
{
    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        ChannelMember::query()
            ->where('channel_id', $data->channelId)
            ->where('actor_id', $data->sender->getChatomId())
            ->update(['left_at' => now()]);

    }
}
