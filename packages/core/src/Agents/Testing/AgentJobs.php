<?php

declare(strict_types=1);

namespace Chatom\Agents\Testing;

use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Internal\Jobs\RunAgentHandler;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class AgentJobs
{
    public static function make(AgentTrigger $trigger): AgentJob
    {
        return new RunAgentHandler($trigger);
    }
}
