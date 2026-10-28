<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal\Services;

use Chatom\Audit\Data\AuditId;
use Illuminate\Support\Str;

/**
 * Mints an audit id from the clock and the process UUID callback, then passes the string to the pure value.
 */
final readonly class AuditIdFactory
{
    public function generate(): AuditId
    {
        return new AuditId((string) Str::uuid7());
    }
}
