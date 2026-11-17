<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Compatibility;

use Chatom\Messages\Models\Message;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Packman\Attributes\Internal;

/** Publishes the legacy host fact while first-party stages consume value facts. */
#[Internal]
final class LegacyHostMessageFacts
{
    public static function put(OperationContext $context, Message $message): void
    {
        $context->put(new SentMessage($message));
    }

    public static function message(OperationContext $context): Message
    {
        return $context->get(SentMessage::class)->message;
    }
}
