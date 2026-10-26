<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Attributes\Api;
use Chatom\Channels\Data\ChannelId;

#[Api(since: '1.0')]
final readonly class MessageReferenceId
{
    public function __construct(public ChannelId $channel, public MessageId $message) {}
}
