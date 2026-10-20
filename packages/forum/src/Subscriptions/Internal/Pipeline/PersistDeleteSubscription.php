<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Internal\Pipeline\Facts\SubscriptionDeleted;
use Chatom\Forum\Subscriptions\Internal\Data\DeleteSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Persistence\ForumSubscriptionStoreRepository;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

/** forum.delete-subscription / Persist: removes the subscriber's row for the target; deleting nothing is an unchanged run. */
final readonly class PersistDeleteSubscription implements Stage
{
    public function __construct(
        private ForumSubscriptionStoreRepository $store,
        private ActorDirectory $actors,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof DeleteSubscriptionCommand);

        $deleted = $this->store->delete(
            memberId: $this->actors->refOf($command->subscriber),
            targetType: $command->targetType,
            targetId: $command->targetId,
        );

        if (! $deleted) {
            $context->markUnchanged();
        }

        $context->put(new SubscriptionDeleted($deleted));
    }
}
