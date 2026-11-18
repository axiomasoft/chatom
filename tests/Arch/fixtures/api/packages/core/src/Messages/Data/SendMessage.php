<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api\Messages\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class SendMessage
{
    public function __construct(public string $channel, public string $body) {}
}
