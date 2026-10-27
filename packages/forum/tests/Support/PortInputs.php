<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Data\SpaceId;
use LogicException;

/** Test fixtures may seed models; operation inputs use the same owner ports as HTTP. */
final class PortInputs
{
    public static function channel(Channel|ChannelSnapshot $channel): ChannelSnapshot
    {
        return $channel instanceof ChannelSnapshot ? $channel
            : app(ChannelSnapshotReader::class)->find(SpaceId::from($channel->chatomSpaceId()), ChannelId::from((string) $channel->getKey()))
                ?? throw new LogicException('Missing fixture channel.');
    }

    public static function message(Message|MessageSnapshot $message): MessageSnapshot
    {
        return $message instanceof MessageSnapshot ? $message
            : app(MessageSnapshotReader::class)->find(SpaceId::from($message->chatomSpaceId()), MessageId::from((string) $message->getKey()))
                ?? throw new LogicException('Missing fixture message.');
    }
}
