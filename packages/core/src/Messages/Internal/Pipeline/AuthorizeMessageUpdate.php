<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Actors\Contracts\Actor;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Data\MessageTransitionContext;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final readonly class AuthorizeMessageUpdate implements Stage
{
    public function __construct(private MessageRepository $messages, private SpacePolicyResolver $policies, private SenderAuthorization $authorization) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof EditMessageInput && $input->actor instanceof Actor);
        $locked = $context->has(LockedMessage::class) ? $context->get(LockedMessage::class)->context : null;
        $message = $locked instanceof MessageTransitionContext
            ? $locked->message
            : $this->messages->findWithTrashed(id: $input->messageId, space: $context->space()->value);

        if (! $message instanceof Message || ! $this->policies->forMessage($message)->update($input->actor, $message)) {
            throw ActionNotAllowedException::forMessage("Actor may not edit message [{$input->messageId}].");
        }

        // Checked on the channel row LockMessage holds, so an edit cannot commit after a
        // concurrent archive; the unlocked authorize run has no channel row and skips it.
        if ($locked instanceof MessageTransitionContext) {
            $this->authorization->assertNotArchived($locked->channel);
        }
    }
}
