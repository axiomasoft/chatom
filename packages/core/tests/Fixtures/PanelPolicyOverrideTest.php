<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Chatom\Policies\Channels\ChannelPolicy;
use Chatom\Policies\Messages\MessagePolicy;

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
