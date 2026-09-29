<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Actors\Contracts\Actor;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final readonly class AuthorizeMessageUpdate implements Stage
{
    public function __construct(private MessageRepository $messages, private SpacePolicyResolver $policies) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof EditMessageInput && $input->actor instanceof Actor);
        $message = $context->has(LockedMessage::class)
            ? $context->get(LockedMessage::class)->context->message
            : $this->messages->findWithTrashed(id: $input->messageId, space: $context->space()->value);

        if (! $message instanceof Message || ! $this->policies->forMessage($message)->update($input->actor, $message)) {
            throw ActionNotAllowedException::forMessage("Actor may not edit message [{$input->messageId}].");
        }
    }
}
