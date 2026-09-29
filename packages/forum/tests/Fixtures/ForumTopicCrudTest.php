<?php

declare(strict_types=1);

use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;

final class ForumFirstPostBoomPipe implements MessagePipe
{
    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        throw new RuntimeException('first-post send failed mid-open');
    }
}
