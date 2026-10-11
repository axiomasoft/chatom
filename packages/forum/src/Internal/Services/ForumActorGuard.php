<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Members\Models\ChannelMember;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;

/**
 * Operations::run() is public, so the principal named inside a command must be the actor the operation runs as.
 * Every forum Authorize stage starts here, which keeps the grant checks below it about one and the same person.
 *
 * The same stages run again in Reauthorize, inside the space transaction, after this guard locks the channel row and
 * then the actor's seat — the order of every core membership and channel transition — so a revoke, mute, role change
 * or delete that commits before the lock is seen, and one that comes later waits for this operation.
 */
final readonly class ForumActorGuard
{
    public function __construct(private ActorDirectory $actors) {}

    /** @throws ActionNotAllowedException */
    public function assertActsAs(OperationContext $context, Actor $principal): void
    {
        if (! $this->actors->refOf($principal)->equals($context->actor())) {
            throw ActionNotAllowedException::forMessage('The command actor is not the operation actor.');
        }
    }

    /** @throws ActionNotAllowedException */
    public function assertAllowed(bool $allowed): void
    {
        if (! $allowed) {
            throw ActionNotAllowedException::forMessage('This action is unauthorized.');
        }
    }

    public function locked(OperationContext $context): bool
    {
        return $context->phase() === Phase::Reauthorize;
    }

    /**
     * Reauthorize: lock the channel row, then the actor's active seat, and say whether that seat still exists. The
     * caller then repeats its Authorize decision: with these rows locked, a concurrent transition has either committed
     * (and is seen) or waits until this operation commits.
     */
    public function lockSeat(Channel $channel, Actor $actor): bool
    {
        // Including a soft-deleted channel, like the Authorize decision (Authorizer::can) this one repeats.
        $locked = $channel->newQuery()->withTrashed()->whereKey($channel->getKey())->lockForUpdate()->first();

        if (! $locked instanceof Channel) {
            return false;
        }

        $ref = $this->actors->refOf($actor);

        return ForumMember::query()
            ->where('channel_id', $locked->getKey())
            ->where('actor_type', $ref->type)->where('actor_id', $ref->id)
            ->whereNull('left_at')
            ->lockForUpdate()
            ->first() instanceof ChannelMember;
    }
}
