<?php

declare(strict_types=1);

namespace Acme\Board\Data;

use Packman\Attributes\Api;

/** The fact board.create-topic leaves on its result: the channel of the new topic. */
#[Api(since: '1.0')]
final readonly class TopicOpened
{
    public function __construct(public string $channelId) {}
}
