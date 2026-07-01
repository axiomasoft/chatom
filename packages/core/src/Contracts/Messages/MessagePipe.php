<?php

declare(strict_types=1);

namespace Chatom\Contracts\Messages;

use Chatom\Data\Messages\SendMessageData;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Closure;

/**
 * A single stage of the send pipeline. Call $next to continue; throw
 * MessageRejectedException to abort the send before persistence.
 *
 * @throws MessageRejectedException to cancel the send
 */
interface MessagePipe
{
    public function handle(SendMessageData $data, Closure $next): mixed;
}
