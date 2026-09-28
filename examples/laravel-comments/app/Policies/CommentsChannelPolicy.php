<?php

declare(strict_types=1);

namespace App\Policies;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;

readonly class CommentsChannelPolicy extends ChannelPolicy
{
    public function update(Chatable $actor, Channel $channel): bool
    {
        return false;
    }
}
