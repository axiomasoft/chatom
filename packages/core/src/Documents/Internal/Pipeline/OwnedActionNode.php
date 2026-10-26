<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Data\MessageSnapshot;

final readonly class OwnedActionNode
{
    public function __construct(public MessageSnapshot $message, public NodeDefinition $definition, public string $instanceId, public int $version) {}
}
