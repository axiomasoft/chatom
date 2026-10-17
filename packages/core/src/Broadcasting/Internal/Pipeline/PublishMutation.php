<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Pipeline;

use Chatom\Broadcasting\Internal\Services\RealtimePublisher;
use Chatom\ChatManager;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Realtime\Internal\Drivers\NullBroadcastDriver;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use LogicException;

final readonly class PublishMutation implements Stage
{
    public function __construct(private RealtimePublisher $publisher, private ChatManager $manager, private SpaceDefinitions $spaces) {}

    public function handle(OperationContext $context): void
    {
        // No realtime transport selected for the space: build no envelope and read nothing.
        if ($this->manager->broadcastDriver($this->spaces->get($context->space())->driverOverride('broadcast')) instanceof NullBroadcastDriver) {
            return;
        }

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
