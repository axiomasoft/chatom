<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Data;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Forum\Subscriptions\Enums\ForumSubscriptionTarget;

/**
 * Command describing a subscription delete: the subscriber and the target (type + id).
 * The single input shape for DeleteSubscriptionAction — built by the controller from
 * the acting Chatable + validated request, never a Request itself.
 */
final readonly class DeleteSubscriptionCommand
{
    public function __construct(
        public Chatable $subscriber,
        public ForumSubscriptionTarget $targetType,
        public string $targetId,
    ) {}
}
