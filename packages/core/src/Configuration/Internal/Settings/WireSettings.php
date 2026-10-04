<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Settings;

final readonly class WireSettings
{
    public function __construct(public string $appId) {}
}
