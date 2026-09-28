<?php

declare(strict_types=1);

namespace Chatom\Forum\Data\Subscriptions;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Forum\Enums\Subscriptions\ForumSubscriptionLevel;
use Chatom\Forum\Enums\Subscriptions\ForumSubscriptionTarget;

/**
 * Command describing a subscription create/update: the subscriber, the target
 * (type + id) and the desired level. The single input shape for
 * SetSubscriptionAction — built by the controller from the acting Chatable +
 * validated request, never a Request itself.
 */
final readonly class SetSubscriptionCommand
{
    public function __construct(
        public Chatable $subscriber,
        public ForumSubscriptionTarget $targetType,
        public string $targetId,
        public ForumSubscriptionLevel $level,
    ) {}
}
