<?php

declare(strict_types=1);

namespace Acme\Threads;

use Chatom\Messages\Contracts\RejectionReason;

/** Why the threads package rejects a message; codes carry the plugin id, as core requires of every non-core reason. */
enum ThreadsRejection: string implements RejectionReason
{
    case DepthExceeded = 'acme.threads.depth_exceeded';

    public function code(): string
    {
        return $this->value;
    }
}
