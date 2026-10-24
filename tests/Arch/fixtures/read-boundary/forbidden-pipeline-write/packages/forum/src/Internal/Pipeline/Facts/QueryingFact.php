<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline\Facts;

use Chatom\Messages\Models\Message;

/** Source probe: the same fact queries and writes the foreign model. Never executed. */
final class QueryingFact
{
    public function touchIt(Message $message): void
    {
        $message->newQuery()->get();
        $message->setAttribute('body', 'x');
        $message->save();
    }
}
