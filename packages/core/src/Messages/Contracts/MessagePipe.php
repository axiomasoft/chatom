<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Closure;

/**
 * A single stage of the send pipeline. Call $next to continue; throw
 * MessageRejectedException to abort the send before persistence.
 *
 * @throws MessageRejectedException to cancel the send
 */
interface MessagePipe
{
    public function handle(SendMessageInput $data, Closure $next): mixed;
}
