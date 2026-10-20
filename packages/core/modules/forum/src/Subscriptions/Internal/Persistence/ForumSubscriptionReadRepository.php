<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read side of the forum subscription store: the subscriber's own subscription list
 * and the single-target lookup. Opens no transactions and performs no mutations. A
 * subscription is a per-viewer object, so every read is scoped to the acting member —
 * a member can only ever read their OWN subscriptions.
 */
final readonly class ForumSubscriptionReadRepository
{
    /**
     * The member's subscriptions, newest first — the list behind GET
     * /forum/subscriptions. Scoped to the member: a viewer never reads another's rows.
     *
     * @return Collection<int, ForumSubscription>
     */
    public function forMember(ActorRef $memberId): Collection
    {
        /** @var Collection<int, ForumSubscription> $subscriptions */
        $subscriptions = ForumSubscription::query()
            ->forMember($memberId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return $subscriptions;
    }

    /**
     * The single subscription a member holds on a target, or null when absent.
     */
    public function findForTarget(
        ActorRef $memberId,
        ForumSubscriptionTarget $targetType,
        string $targetId,
    ): ?ForumSubscription {
        return ForumSubscription::query()
            ->forTarget($memberId, $targetType, $targetId)
            ->first();
    }
}
