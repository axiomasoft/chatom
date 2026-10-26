<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\ChannelListingPolicy;
use Chatom\Authorization\Internal\Policies\MessagePolicy;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Illuminate\Database\Query\Builder;

final readonly class AlwaysDenyChannelPolicy extends ChannelPolicy implements ChannelListingPolicy
{
    public function view(Actor $actor, Channel $channel): bool
    {
        return false;
    }

    public function constrain(Builder $coreChannelIds, SpaceId $space, ActorRef $viewer): void
    {
        $coreChannelIds->whereRaw('1 = 0');
    }
}

final readonly class AlwaysAllowChannelPolicy extends ChannelPolicy implements ChannelListingPolicy
{
    public function view(Actor $actor, Channel $channel): bool
    {
        return true;
    }

    public function constrain(Builder $coreChannelIds, SpaceId $space, ActorRef $viewer): void
    {
        $coreChannelIds->whereRaw('1 = 1');
    }
}

final readonly class TightenedMessagePolicy extends MessagePolicy
{
    public function update(Actor $actor, Message $message): bool
    {
        return parent::update($actor, $message) && false;
    }
}

class OverrideLockedChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'locked';

    protected string $chatomEntity = 'channels';
}

class OverrideOpenChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'open';

    protected string $chatomEntity = 'channels';
}

class OverrideStrictChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'strict';

    protected string $chatomEntity = 'channels';
}

class OverrideLockedMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'locked';

    protected string $chatomEntity = 'messages';
}

class OverrideOpenMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'open';

    protected string $chatomEntity = 'messages';
}

class OverrideStrictMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'strict';

    protected string $chatomEntity = 'messages';
}
