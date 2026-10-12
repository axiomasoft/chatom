<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Pipeline;

use Chatom\Authorization\Contracts\ChannelPolicies;
use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Operations\Contracts\ReceiptPolicy;
use Chatom\Operations\Data\ReceiptReplay;
use Chatom\Operations\Data\ReceiptRequest;
use Chatom\Operations\Data\ReceiptResource;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Pipeline\OperationContext;

/**
 * Idempotency of forum.create-topic. The client key is the X-Idempotency-Key header; the intent is everything the
 * client decided about the topic, so a retry with another title or body under the same key is a conflict, not a replay.
 */
final readonly class CreateTopicReceipts implements ReceiptPolicy
{
    public const string RESOURCE = 'forum_topic';

    public function __construct(private ForumTopicReadRepository $topics, private ChannelLookup $channels, private ChannelPolicies $policies) {}

    public function intent(OperationContext $context): ?ReceiptRequest
    {
        $command = $context->command();
        assert($command instanceof CreateTopicCommand);

        if ($command->clientKey === null || $command->clientKey === '') {
            return null;
        }

        $tags = $command->tagSlugs;
        sort($tags);

        return new ReceiptRequest(
            targetKey: 'forum:topics',
            clientKey: $command->clientKey,
            intent: [
                'title' => $command->title,
                'body' => $command->body,
                'content' => $command->content?->toArray(),
                'forum_mode' => $command->forumMode,
                'category' => $command->categorySlug,
                'tags' => $tags,
            ],
        );
    }

    public function completion(OperationContext $context): ReceiptResource
    {
        return new ReceiptResource(self::RESOURCE, StoredValue::string($context->get(ForumTopic::class)->getKey()));
    }

    public function replay(OperationContext $context, ReceiptReplay $replay): void
    {
        $topic = $replay->resourceId === null ? null : $this->topics->findByChannelId($replay->resourceId);

        $topic ?? throw ReceiptIntentException::forMessage('Committed create-topic receipt has no topic.');

        // A replay describes the topic as a read would: an author who can no longer open its channel gets the answer
        // of a topic that does not exist, never its current pointers and scores.
        $command = $context->command();
        assert($command instanceof CreateTopicCommand);
        $channel = $this->channels->find(id: StoredValue::string($topic->getKey()), space: $context->space()->value);

        // The channel as committed now (a plain read may answer from a snapshot older than the transaction's locks);
        // the policy's seat read is current here too (the replay runs with current seat reads).
        if ($channel instanceof Channel) {
            $channel = $channel->newQuery()->whereKey($channel->getKey())->lockForUpdate()->first();
        }

        if (! $channel instanceof Channel || ! $this->policies->forChannel($channel)->view($command->author, $channel)) {
            throw ChannelNotFoundException::forMessage('Unknown forum topic.');
        }

        $context->put($topic);
    }
}
