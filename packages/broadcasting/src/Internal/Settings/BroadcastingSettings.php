<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Settings;

final readonly class BroadcastingSettings
{
    public const int DEFAULT_MAX_PAYLOAD_BYTES = 8192;

    public function __construct(public int $maxPayloadBytes) {}
}
