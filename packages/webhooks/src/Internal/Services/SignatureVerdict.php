<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

final class SignatureVerdict
{
    public function __construct(
        public readonly bool $accepted,
        public readonly ?string $reason = null,
    ) {}

    public static function accept(): self
    {
        return new self(accepted: true);
    }

    public static function reject(string $reason): self
    {
        return new self(accepted: false, reason: $reason);
    }
}
