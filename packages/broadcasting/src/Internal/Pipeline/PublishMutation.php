<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Pipeline;

use Chatom\Broadcasting\Internal\Services\RealtimePublisher;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use LogicException;

final readonly class PublishMutation implements Stage
{
    public function __construct(private RealtimePublisher $publisher) {}

    public function handle(OperationContext $context): void
    {
        match ($context->operation()) {
            'message.edit' => $this->publisher->messageEdited($context),
            'message.delete' => $this->publisher->messageDeleted($context),
            'reaction.add' => $this->publisher->reactionAdded($context),
            'reaction.remove' => $this->publisher->reactionRemoved($context),
            'node.act' => $this->publisher->nodeUpdated($context),
            'member.add' => $this->publisher->memberAdded($context),
            'channel.create', 'channel.open-direct' => $this->publisher->bootstrappedMembers($context),
            'member.remove' => $this->publisher->memberRemoved($context),
            'read.mark' => $this->publisher->messagesRead($context),
            default => throw new LogicException('Unsupported broadcasting operation: '.$context->operation()),
        };
    }
}
