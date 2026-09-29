<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

final readonly class PresenceSettings
{
    public function __construct(
        public int $heartbeatTtl,
        public int $typingTtl,
    ) {}

}
