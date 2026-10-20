<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelPolicies;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumCategoryReadRepository;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumTagReadRepository;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Members\Data\MemberView;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Eloquent\Model;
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
        private ForumActorGuard $guard,
        private ChannelPolicies $policies,
    ) {}

    /**
     * Assert the (type, id) target exists — and, for a topic, that $subscriber is a
     * member of its channel. A topic target_id is the topic's CHANNEL id. $locked (Reauthorize) checks the locked
     * target row, and for a topic the locked channel and seat.
     *
     * @throws ValidationException
     */
    public function assertValid(
        Actor $subscriber,
        ForumSubscriptionTarget $targetType,
        string $targetId,
        ?string $space,
        bool $locked = false,
    ): void {
        match ($targetType) {
            ForumSubscriptionTarget::Topic => $this->assertTopic(subscriber: $subscriber, channelId: $targetId, space: $space, locked: $locked),
            ForumSubscriptionTarget::Category => $this->assertExists(exists: $this->row($this->categories->findById($targetId), $locked) instanceof ForumCategory),
            ForumSubscriptionTarget::Tag => $this->assertExists(exists: $this->row($this->tags->findById($targetId), $locked) instanceof ForumTag),
        };
    }

    /**
     * @template TModel of Model
     *
     * @param  TModel|null  $row
     * @return TModel|null
     */
    private function row(?Model $row, bool $locked): ?Model
    {
        return $row instanceof Model && $locked ? $row->newQuery()->whereKey($row->getKey())->lockForUpdate()->first() : $row;
    }

    /**
     * A topic target must resolve to an existing topic whose channel the subscriber may view: a member of a channel
     * that is not deleted, which the space's channel policy shows it — you cannot watch a topic you may not open. Every
     * failure answers with the same 422, so the response does not tell a private topic exists.
     *
     * @throws ValidationException
     */
    private function assertTopic(Actor $subscriber, string $channelId, ?string $space, bool $locked): void
    {
        $topic = $this->topics->findByChannelId($channelId);

        $this->assertExists(exists: $topic instanceof ForumTopic);

        $channel = ForumChannel::query()->whereKey($channelId)->first();
        $visible = $channel instanceof Channel
            && (! $locked || $this->guard->lockedAllows(channel: $channel, actor: $subscriber, action: null, write: false))
            && $this->authorization->memberOf(
                ChannelId::from($channelId),
                $this->actors->refOf($subscriber),
                SpaceId::from($space ?? throw new TypeError('A topic subscription requires an explicit space.')),
            ) instanceof MemberView
            && $this->policies->forChannel($channel)->view($subscriber, $channel);

        // A topic the subscriber cannot see answers like a missing one: the same 422 body, no existence oracle.
        $this->assertExists(exists: $visible);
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
