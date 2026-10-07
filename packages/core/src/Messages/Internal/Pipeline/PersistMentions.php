<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Mentions\Internal\Contracts\MentionRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Support\Internal\Values;

final readonly class PersistMentions implements Stage
{
    public function __construct(
        private MentionRepository $mentions,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        if ($data->mentions !== []) {
            $this->mentions->storeForMessage(
                messageId: Values::string($context->get(SentMessage::class)->message->getKey()),
                userIds: $data->mentions,
                space: $data->space,
            );
        }

    }
}
