<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Closure;

/**
 * A single stage of the send pipeline. Call $next to continue; throw
 * MessageRejectedException to abort the send before persistence.
 *
 * @throws MessageRejectedException to cancel the send
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface MessagePipe
{
    public function handle(MessagePipeData $data, Closure $next): mixed;
}
