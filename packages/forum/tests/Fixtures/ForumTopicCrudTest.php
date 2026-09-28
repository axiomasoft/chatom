<?php

declare(strict_types=1);

use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Data\SendMessageData;

final class ForumFirstPostBoomPipe implements MessagePipe
{
    public function handle(SendMessageData $data, Closure $next): mixed
    {
        throw new RuntimeException('first-post send failed mid-open');
    }
}
