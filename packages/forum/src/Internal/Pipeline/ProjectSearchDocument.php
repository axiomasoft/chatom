<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Search\Internal\Persistence\ForumSearchStoreRepository;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Pipeline\MessageMutation;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final readonly class ProjectSearchDocument implements Stage
{
    public function __construct(
        private ForumSearchStoreRepository $store,
        private ForumTopicReadRepository $topics,
        private ForumSettings $settings,
        private Messages $messages,
    ) {}

    public function handle(OperationContext $context): void
    {
        if ($context->operation() === 'message.send' && $context->space()->value !== $this->settings->space) {
            return;
        }

        if ($context->operation() === 'message.delete') {
            $this->store->delete($context->get(MessageMutation::class)->message->id->value);

            return;
        }

        $message = $context->operation() === 'message.send'
            ? $this->messages->find(new FindMessage(MessageId::from(StoredValue::key($context->get(SentMessage::class)->message->getKey())), $context->space()))
            : $context->get(MessageMutation::class)->message;

        $this->projectMessage($message);
    }

    public function projectMessage(MessageView $message): void
    {
        $channelId = $message->channel->value;
        $topic = $this->topics->findByChannelId($channelId);

        if (! $topic instanceof ForumTopic) {
            return;
        }

        $this->store->upsert(
            messageId: $message->id->value,
            channelId: $channelId,
            categoryId: $topic->category_id !== null ? (string) $topic->category_id : null,
            authorId: $message->sender,
            bodyText: $message->body,
            createdAt: $message->createdAt,
        );
    }
}
