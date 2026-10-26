<?php

declare(strict_types=1);

namespace Chatom\Authorization\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Contracts\ChannelPolicies;
use Chatom\Authorization\Data\AccessDecision;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Spaces\Data\SpaceId;

final readonly class ReadChannelAccess implements ChannelAccess
{
    public function __construct(
        private ChannelRepository $channels,
        private ActorDirectory $actors,
        private ChannelPolicies $policies,
        private Authorizer $authorization,
    ) {}

    public function view(SpaceId $space, ChannelId $channel, ActorRef $actor): bool
    {
        $row = $this->channels->find($channel->value, $space->value);

        return $row !== null && $this->policies->forChannel($row)->view($this->actors->resolve($actor), $row);
    }

    public function decide(SpaceId $space, ChannelId $channel, ActorRef $actor, GrantableAction $action): AccessDecision
    {
        $row = $this->channels->find($channel->value, $space->value);

        if ($row === null || ! $this->policies->forChannel($row)->view($this->actors->resolve($actor), $row)) {
            return new AccessDecision(false, 'channel_not_found');
        }
        $allowed = $this->authorization->can($actor, $action, $channel, $space);

        if ($allowed && $action === ChannelAction::UpdateChannel) {
            $allowed = $this->policies->forChannel($row)->update($this->actors->resolve($actor), $row);
        }

        return new AccessDecision($allowed, $allowed ? null : 'action_not_allowed');
    }
}
