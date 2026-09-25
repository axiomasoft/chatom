<?php

declare(strict_types=1);

namespace App\Policies;

use Chatom\Contracts\Chatable;
use Chatom\Models\Channels\Channel;
use Chatom\Policies\Channels\ChannelPolicy;

readonly class CommentsChannelPolicy extends ChannelPolicy
{
    public function update(Chatable $actor, Channel $channel): bool
    {
        return false;
    }
}
