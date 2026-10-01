<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Actions;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Forum\Subscriptions\Internal\Data\SetSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Forum\Subscriptions\Internal\Persistence\ForumSubscriptionStoreRepository;
use Chatom\Forum\Subscriptions\Internal\Services\ForumSubscriptionTargetValidator;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;

/**
 * Creates or updates a subscriber's watch on a forum target (topic|category|tag) to a
 * level, returning the resulting row.
 *
 * The target is VALIDATED before the write — it must exist, and a topic target
 * additionally requires channel membership (you cannot watch a topic you may not see).
 * The write itself is an idempotent UPSERT keyed on the unique (member, target_type,
 * target_id) triple (the one-subscription-per-target rule is a DB constraint), so a
 * repeat with a new level switches it and a concurrent duplicate cannot insert a
 * second row. The whole sequence runs inside one DB::transaction.
 */
final readonly class SetSubscriptionAction
{
    public function __construct(
        private ForumSubscriptionTargetValidator $validator,
        private ForumSubscriptionStoreRepository $store,
        private ForumCompanionContext $context,
    ) {}

    public function execute(SetSubscriptionCommand $command, ?string $space): ForumSubscription
    {
        $this->validator->assertValid(
            subscriber: $command->subscriber,
            targetType: $command->targetType,
            targetId: $command->targetId,
            space: $space,
        );

        $memberId = app(ActorDirectory::class)->refOf($command->subscriber);

        return app(SpaceTransactions::class)->run(SpaceId::from(($this->context->space())->getId()), fn (): ForumSubscription => $this->store->upsert(
            memberId: $memberId,
            targetType: $command->targetType,
            targetId: $command->targetId,
            level: $command->level,
        ));
    }
}
