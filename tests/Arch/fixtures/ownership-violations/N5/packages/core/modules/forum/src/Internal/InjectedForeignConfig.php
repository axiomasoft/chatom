<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal;

/** N5: a module reads the config root of another module. */
final class InjectedForeignConfig
{
    public function timeout(): mixed
    {
        return config('chatom-webhooks.delivery.timeout_seconds');
    }
}
