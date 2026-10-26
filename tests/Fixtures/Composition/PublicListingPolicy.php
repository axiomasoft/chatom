<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\ChannelListingPolicy;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Query\Builder;

/** Example host adapter: public and moderator access need no seat; an active seat cannot override denial. */
final readonly class PublicListingPolicy extends ChannelPolicy implements ChannelListingPolicy
{
    public function view(Actor $actor, Channel $channel): bool
    {
        return $channel->name !== 'denied' && ($channel->name === 'public' || $actor->getChatomId() === 'moderator');
    }

    public function constrain(Builder $coreChannelIds, SpaceId $space, ActorRef $viewer): void
    {
        $coreChannelIds->where('name', '!=', 'denied');

        if ($viewer->id !== 'moderator') {
            $coreChannelIds->where('name', 'public');
        }
    }
}
