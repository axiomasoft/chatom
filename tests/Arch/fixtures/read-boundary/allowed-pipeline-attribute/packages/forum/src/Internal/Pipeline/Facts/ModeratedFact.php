<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline\Facts;

use Chatom\Messages\Models\Message;

/** Source probe: a model-backed pipeline fact reads one recorded attribute. Never executed. */
final class ModeratedFact
{
    public function body(Message $message): string
    {
        return (string) $message->body;
    }
}
