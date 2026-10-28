<?php

declare(strict_types=1);

namespace Fixture\App;

use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Audit\Data\AuditRecord;

final class Caller
{
    public function run(AgentTrigger $trigger): void
    {
        AuditRecord::forActor();
        $trigger->withInvocation('echo');
        $trigger?->withInvocation('echo');
        $trigger?->name();
    }
}
