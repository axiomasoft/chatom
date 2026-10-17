<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

/**
 * Result of one URL check. Pin is the address the client must connect to.
 */
final class EgressDecision
{
    public function __construct(
        public readonly bool $allowed,
        public readonly ?string $reason,
        public readonly ?string $url = null,
        public readonly ?string $host = null,
        public readonly ?int $port = null,
        public readonly ?string $pin = null,
    ) {}

    public static function allow(string $url, string $host, int $port, string $pin): self
    {
        return new self(allowed: true, reason: null, url: $url, host: $host, port: $port, pin: $pin);
    }

    public static function deny(string $reason): self
    {
        return new self(allowed: false, reason: $reason);
    }
}
