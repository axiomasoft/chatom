<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Platform;

use AgenToolsPlatform\Core\Common\InputPayload;
use AgenToolsPlatform\Core\Common\InstanceId;
use AgenToolsPlatform\Core\Context\ContextSnapshot;
use AgenToolsPlatform\Core\Security\ExecutionContext;

/** Trusted host mapping. The host owns session binding, snapshot freshness and ref hydration. */
final readonly class IntakeContext
{
    public function __construct(public ExecutionContext $execution, public ContextSnapshot $snapshot,
        public InstanceId $instance, public InputPayload $payload) {}
}
