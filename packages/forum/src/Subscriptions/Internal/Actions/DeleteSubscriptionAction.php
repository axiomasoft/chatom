<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Actions;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Forum\Subscriptions\Internal\Data\DeleteSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Persistence\ForumSubscriptionStoreRepository;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;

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
        private ForumCompanionContext $context,
    ) {}

    /**
     * @return bool whether a subscription row was removed
     */
    public function execute(DeleteSubscriptionCommand $command): bool
    {
        $memberId = app(ActorDirectory::class)->refOf($command->subscriber);

        return app(SpaceTransactions::class)->run(SpaceId::from(($this->context->space())->getId()), fn (): bool => $this->store->delete(
            memberId: $memberId,
            targetType: $command->targetType,
            targetId: $command->targetId,
        ));
    }
}
