<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\DeleteMessageInput;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final readonly class LockMessage implements Stage
{
    public function __construct(private MessageRepository $messages) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof EditMessageInput || $input instanceof DeleteMessageInput);
        $context->put(new LockedMessage($this->messages->lockMessageTransition(channelId: $input->channelId, messageId: $input->messageId, space: $context->space()->value)));
    }
}
