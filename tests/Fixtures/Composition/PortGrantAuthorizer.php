<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Members\Data\MemberView;
use Chatom\Spaces\Data\SpaceId;

final readonly class PortGrantAuthorizer implements Authorizer
{
    public function __construct(private Authorizer $base) {}

    public function memberOf(ChannelId $channel, ActorRef $actor, ?SpaceId $space = null): ?MemberView
    {
        return $this->base->memberOf($channel, $actor, $space);
    }

    public function can(ActorRef $actor, GrantableAction $action, ChannelId $channel, ?SpaceId $space = null): bool
    {
        return ($action === ChannelAction::DeleteAnyMessage && $actor->id === 'reader') || $this->base->can($actor, $action, $channel, $space);
    }

    public function authorize(ActorRef $actor, GrantableAction $action, ChannelId $channel, ?SpaceId $space = null): void
    {
        if (! $this->can($actor, $action, $channel, $space)) {
            throw ActionNotAllowedException::forMessage('Denied.');
        }
    }
}
