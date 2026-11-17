<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ResolveNode implements Stage
{
    public function __construct(private NodeActions $nodes, private SpaceTransactions $transactions) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);
        $node = $this->nodes->resolve(messageId: $input->messageId, instanceId: $input->instanceId, space: $input->space);

        if ($node instanceof ResolvedNode) {
            $this->transactions->assertSame($context->space(), $node->instance);
        }
        $context->put($node);
    }
}
