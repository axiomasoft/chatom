<?php

declare(strict_types=1);

namespace App\Policies;

use Chatom\Actors\Contracts\Actor;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;

readonly class CommentsChannelPolicy extends ChannelPolicy
{
    public function update(Actor $actor, Channel $channel): bool
    {
        return false;
    }
}
