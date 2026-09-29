<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Documents\Exceptions\ExtensionInstanceNotFoundException;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceTransactions;

final readonly class ResolveNode implements Stage
{
    public function __construct(private NodeActions $nodes, private MessageRepository $messages, private SpaceTransactions $transactions) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);
        $message = $this->messages->findWithTrashed(id: $input->messageId, space: $input->space)
            ?? throw ExtensionInstanceNotFoundException::forMessage('Extension instance is not available.');
        $node = $this->nodes->node(message: $message, instanceId: $input->instanceId);
        $definition = $this->nodes->interactiveDefinition($node);
        $instance = $this->nodes->childRow(definition: $definition, messageId: $input->messageId, instanceId: $input->instanceId, space: $input->space);
        $this->transactions->assertSame($context->space(), $instance);
        $context->put(new ResolvedNode(message: $message, definition: $definition, instance: $instance, handler: $this->nodes->handler($definition), version: $this->nodes->version($node, $definition)));
    }
}
