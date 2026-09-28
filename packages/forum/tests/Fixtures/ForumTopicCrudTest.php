<?php

declare(strict_types=1);

use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Internal\Data\SendMessageInput;

final class ForumFirstPostBoomPipe implements MessagePipe
{
    public function handle(SendMessageInput $data, Closure $next): mixed
    {
        throw new RuntimeException('first-post send failed mid-open');
    }
}
