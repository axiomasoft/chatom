<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Authorization\Internal\Policies\MessagePolicy;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

final readonly class AlwaysDenyChannelPolicy extends ChannelPolicy
{
    public function view(Actor $actor, Channel $channel): bool
    {
        return false;
    }
}

final readonly class AlwaysAllowChannelPolicy extends ChannelPolicy
{
    public function view(Actor $actor, Channel $channel): bool
    {
        return true;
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
