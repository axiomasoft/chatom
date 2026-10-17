<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Members\Data\MemberView;
use Chatom\Spaces\Data\SpaceId;

/**
 * Local Authorizer for path fixtures. The package does not depend on Mockery.
 */
final class AttachmentPathAuthorizer implements Authorizer
{
    public static ?self $current = null;

    public int $authorizations = 0;

    /** @param array<string, mixed> $spaces */
    public function __construct(
        private array $spaces,
        private string $actorId,
    ) {}

    public function memberOf(ChannelId $channel, ActorRef $actor, ?SpaceId $space = null): ?MemberView
    {
        return null;
    }

    public function can(ActorRef $actor, GrantableAction $action, ChannelId $channel, ?SpaceId $space = null): bool
    {
        return $this->allowed($actor, $action, $space);
    }

    public function authorize(ActorRef $actor, GrantableAction $action, ChannelId $channel, ?SpaceId $space = null): void
    {
        $this->authorizations++;

        if (! $this->allowed($actor, $action, $space)) {
            throw ActionNotAllowedException::forMessage('unexpected authorization');
        }
    }

    private function allowed(ActorRef $actor, GrantableAction $action, ?SpaceId $space): bool
    {
        return $actor->id === $this->actorId
            && $action === ChannelAction::SendMessage
            && $space !== null
            && array_key_exists($space->value, $this->spaces);
    }
}
