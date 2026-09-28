<?php

declare(strict_types=1);

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;

final class ForumFirstPostBoomPipe implements MessagePipe
{
    public function handle(SendMessageData $data, Closure $next): mixed
    {
        throw new RuntimeException('first-post send failed mid-open');
    }
}
