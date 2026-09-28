<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Authorization\Internal\Policies\MessagePolicy;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;

final readonly class AlwaysDenyChannelPolicy extends ChannelPolicy
{
    public function view(Chatable $actor, Channel $channel): bool
    {
        return false;
    }
}

final readonly class AlwaysAllowChannelPolicy extends ChannelPolicy
{
    public function view(Chatable $actor, Channel $channel): bool
    {
        return true;
    }
}

final readonly class TightenedMessagePolicy extends MessagePolicy
{
    public function update(Chatable $actor, Message $message): bool
    {
        return parent::update($actor, $message) && false;
    }
}
