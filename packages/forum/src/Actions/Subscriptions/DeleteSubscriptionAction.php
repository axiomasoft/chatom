<?php

declare(strict_types=1);

namespace Chatom\Forum\Actions\Subscriptions;

use Chatom\Forum\Data\Subscriptions\DeleteSubscriptionCommand;
use Chatom\Forum\Repositories\Subscriptions\ForumSubscriptionStoreRepository;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a subscriber's watch on a forum target. Idempotent: deleting an absent
 * subscription is a no-op that reports false. A subscription is a per-viewer object, so
 * the delete is scoped to the acting member's own row — a member can only remove their
 * own subscription.
 */
final readonly class DeleteSubscriptionAction
{
    public function __construct(
        private ForumSubscriptionStoreRepository $store,
    ) {}

    /**
     * @return bool whether a subscription row was removed
     */
    public function execute(DeleteSubscriptionCommand $command): bool
    {
        $memberId = (string) $command->subscriber->getChatomId();

        return DB::transaction(fn (): bool => $this->store->delete(
            memberId: $memberId,
            targetType: $command->targetType,
            targetId: $command->targetId,
        ));
    }
}
