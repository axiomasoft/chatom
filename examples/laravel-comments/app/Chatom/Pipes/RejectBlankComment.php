<?php

declare(strict_types=1);

namespace App\Chatom\Pipes;

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Closure;

final class RejectBlankComment implements MessagePipe
{
    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if (trim($data->body) === 'BLOCKED') {
            throw new MessageRejectedException(reason: 'blocked_comment');
        }

        return $next($data);
    }
}
