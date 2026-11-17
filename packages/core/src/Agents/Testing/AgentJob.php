<?php

declare(strict_types=1);

namespace Chatom\Agents\Testing;

use Chatom\Agents\Contracts\AgentTrigger;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Observation surface of the real queued handler; invoke handle through Laravel's container. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface AgentJob
{
    public AgentTrigger $trigger { get; }

    public function uniqueId(): string;
}
