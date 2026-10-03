<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Subscriptions\Internal\Data\SetSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Persistence\ForumSubscriptionStoreRepository;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

/** forum.set-subscription / Persist: upserts the subscriber's row for the target at the requested level. */
final readonly class PersistSetSubscription implements Stage
{
    public function __construct(
        private ForumSubscriptionStoreRepository $store,
        private ActorDirectory $actors,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof SetSubscriptionCommand);

        $context->put($this->store->upsert(
            memberId: $this->actors->refOf($command->subscriber),
            targetType: $command->targetType,
            targetId: $command->targetId,
            level: $command->level,
        ));
    }
}
