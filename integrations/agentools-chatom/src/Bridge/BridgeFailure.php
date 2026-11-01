<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use RuntimeException;

/** Content-free boundary diagnostics. No owner/provider exception text is retained. */
final class BridgeFailure extends RuntimeException
{
    public readonly string $reason;

    public function __construct(string $reason)
    {
        $this->reason = preg_match('/^[A-Z][A-Z0-9_]{0,95}$/D', $reason) === 1 ? $reason : 'BRIDGE_FAILURE_INVALID';
        parent::__construct($this->reason);
    }
}
