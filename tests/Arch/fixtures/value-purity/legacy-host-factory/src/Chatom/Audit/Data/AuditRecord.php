<?php

declare(strict_types=1);

namespace Chatom\Audit\Data;

final readonly class AuditRecord
{
    public function __construct(public string $outcome) {}

    /** @deprecated 1.0 Host-only container adapter. */
    public static function forActor(): self
    {
        resolve(self::class);

        return new self('ok');
    }
}
