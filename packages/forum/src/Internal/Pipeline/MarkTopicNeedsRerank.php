<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingStoreRepository;
use Chatom\Messages\Pipeline\MessageMutation;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final readonly class MarkTopicNeedsRerank implements Stage
{
    public function __construct(private ForumRankingStoreRepository $ranking, private ForumSettings $settings) {}

    public function handle(OperationContext $context): void
    {
        if ($context->space()->value !== $this->settings->space) {
            return;
        }

        if ($context->operation() === 'message.delete') {
            $this->ranking->markDirtyByChannel($context->get(MessageMutation::class)->message->channel->value);

            return;
        }

        $message = $context->get(SentMessage::class)->message;
        $this->ranking->markDirtyByChannel(StoredValue::string($message->getAttribute('channel_id')));
    }
}
