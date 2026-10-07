<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Data\ChannelId;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumCategoryReadRepository;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumTagReadRepository;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Members\Data\MemberView;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Validation\ValidationException;
use TypeError;

/**
 * Read-only evaluator that validates a subscription TARGET before the row is written:
 * the target must EXIST, and — for a topic — the subscriber must be a MEMBER of the
 * topic channel (you cannot watch a topic you may not see). Category/tag existence is
 * checked against the taxonomy; their VIEW-ACL is category-first and enforced on the
 * read path, so a subscription row for a category/tag is harmless without a membership
 * check here (a later slice may narrow this once category ACLs are wired).
 *
 * No persistence, no Request — a pure evaluator (canon: *Service read-only). It only
 * throws ValidationException (422) on an unknown target and NotAMember on a
 * non-member topic — the Authorize stage calls it before the upsert.
 */
final readonly class ForumSubscriptionTargetValidator
{
    public function __construct(
        private ForumTopicReadRepository $topics,
        private ForumCategoryReadRepository $categories,
        private ForumTagReadRepository $tags,
        private Authorizer $authorization,
        private ActorDirectory $actors,
    ) {}

    /**
     * Assert the (type, id) target exists — and, for a topic, that $subscriber is a
     * member of its channel. A topic target_id is the topic's CHANNEL id.
     *
     * @throws ValidationException
     */
    public function assertValid(
        Actor $subscriber,
        ForumSubscriptionTarget $targetType,
        string $targetId,
        ?string $space,
    ): void {
        match ($targetType) {
            ForumSubscriptionTarget::Topic => $this->assertTopic(subscriber: $subscriber, channelId: $targetId, space: $space),
            ForumSubscriptionTarget::Category => $this->assertExists(exists: $this->categories->findById($targetId) instanceof ForumCategory),
            ForumSubscriptionTarget::Tag => $this->assertExists(exists: $this->tags->findById($targetId) instanceof ForumTag),
        };
    }

    /**
     * A topic target must resolve to an existing topic AND the subscriber must be a
     * member of its channel — you cannot watch a topic you may not participate in.
     *
     * @throws ValidationException
     */
    private function assertTopic(Actor $subscriber, string $channelId, ?string $space): void
    {
        $topic = $this->topics->findByChannelId($channelId);

        $this->assertExists(exists: $topic instanceof ForumTopic);

        $member = $this->authorization->memberOf(
            ChannelId::from($channelId),
            $this->actors->refOf($subscriber),
            SpaceId::from($space ?? throw new TypeError('A topic subscription requires an explicit space.')),
        );

        if (! $member instanceof MemberView) {
            throw ValidationException::withMessages([
                'target_id' => ['You must be a member of the topic to subscribe to it.'],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertExists(bool $exists): void
    {
        if (! $exists) {
            throw ValidationException::withMessages([
                'target_id' => ['The subscription target does not exist.'],
            ]);
        }
    }
}
