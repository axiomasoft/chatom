<?php

declare(strict_types=1);

namespace App\Chatom\Pipes;

use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Closure;

final class RejectBlankComment implements MessagePipe
{
    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        if (trim($data->body()) === 'BLOCKED') {
            throw new MessageRejectedException(reason: 'blocked_comment');
        }

        return $next($data);
    }
}
