<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Forum\Subscriptions\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Enums\ForumSubscriptionTarget;

/**
 * Command describing a subscription create/update: the subscriber, the target
 * (type + id) and the desired level. The single input shape for
 * SetSubscriptionAction — built by the controller from the acting Actor +
 * validated request, never a Request itself.
 */
final readonly class SetSubscriptionCommand
{
    public function __construct(
        public Actor $subscriber,
        public ForumSubscriptionTarget $targetType,
        public string $targetId,
        public ForumSubscriptionLevel $level,
    ) {}
}
