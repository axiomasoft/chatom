<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\DeleteMessageInput;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AuthorizeMessageDelete implements Stage
{
    public function __construct(private MessageRepository $messages, private SpacePolicyResolver $policies) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof DeleteMessageInput);
        $message = $context->has(LockedMessageMutation::class)
            ? $context->get(LockedMessageMutation::class)->context->message
            : $this->messages->findWithTrashed(id: $input->messageId, space: $context->space()->value);

        if (! $message instanceof Message || ! $this->policies->forMessage($message)->delete($input->actor, $message)) {
            throw ActionNotAllowedException::forMessage("Actor may not delete message [{$input->messageId}].");
        }
    }
}
