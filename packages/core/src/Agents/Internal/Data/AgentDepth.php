<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Data;

use Packman\Attributes\Internal;

#[Internal]
final readonly class AgentDepth
{
    public function __construct(public int $value) {}
}
