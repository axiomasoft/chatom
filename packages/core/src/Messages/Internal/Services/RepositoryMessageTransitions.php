<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Services;

use Chatom\Messages\Contracts\MessageTransitions;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Operations\Data\MessageTransition;
use Chatom\Operations\Data\MessageTransitionOutcome;
use Chatom\Operations\Internal\Data\MessageTransitionContext;
use Packman\Attributes\Internal;

#[Internal]
final readonly class RepositoryMessageTransitions implements MessageTransitions
{
    public function __construct(private MessageRepository $messages) {}

    public function lock(string $channelId, string $messageId, ?string $space = null): MessageTransition
    {
        $context = $this->messages->lockMessageTransition(
            channelId: $channelId,
            messageId: $messageId,
            space: $space,
        );

        return new MessageTransition($context->channel, $context->message, $context->space);
    }

    public function update(MessageTransition $context, array $attributes, int $expectedRevision): MessageTransitionOutcome
    {
        $result = $this->messages->transitionMessageUpdate(
            context: new MessageTransitionContext($context->channel, $context->message, $context->space),
            attributes: $attributes,
            expectedRevision: $expectedRevision,
        );

        return new MessageTransitionOutcome($result->code->value, $result->message);
    }
}
