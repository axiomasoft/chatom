<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceTransactions;

final readonly class LockMessageChannel implements Stage
{
    public function __construct(private ChannelRepository $channels, private NodeActions $nodes, private SpaceTransactions $transactions) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);
        $channel = $this->channels->lockChannelForSend(channelId: $input->channelId, space: $input->space);
        // The document, kind, version and child row must all come from the locked state,
        // before receipt intent is computed or a handler makes a transition.
        $node = $this->nodes->resolve(messageId: $input->messageId, instanceId: $input->instanceId, space: $input->space, locked: true);
        $this->transactions->assertSame($context->space(), $node->instance);
        $context->put(new LockedMessageChannel(channel: $channel, node: $node));
    }
}
