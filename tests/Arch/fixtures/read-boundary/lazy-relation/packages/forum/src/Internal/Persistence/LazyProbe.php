<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Messages\Models\Message;

/** Source probe: a lazy relation traversal on a foreign model. Never executed. */
final class LazyProbe
{
    public function titleOf(Message $message): mixed
    {
        return $message->channel;
    }
}
