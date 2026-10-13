<?php

declare(strict_types=1);

namespace Chatom\Agents\Triggers;

use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\TriggerPolicy;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

/** Typed text mentions use @type:id; legacy document userId mentions target users only. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class MentionTrigger implements TriggerPolicy
{
    public function shouldTrigger(AgentTrigger $trigger): bool
    {
        $target = preg_quote((string) $trigger->agent, '/');

        return preg_match('/(?<![\\w@])@'.$target.'(?![\\w.:-])/u', $trigger->message->body) === 1;
    }
}
