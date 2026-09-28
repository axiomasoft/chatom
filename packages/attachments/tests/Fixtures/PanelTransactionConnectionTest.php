<?php

declare(strict_types=1);

use Chatom\Attachments\Models\Attachment;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

class TxnAlphaChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'channels';
}

class TxnAlphaMember extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'members';
}

class TxnAlphaMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'messages';
}

class TxnAlphaAttachment extends Attachment
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'attachments';
}

class TxnBoomPipe implements MessagePipe
{
    public function handle(mixed $passable, Closure $next): mixed
    {
        throw new RuntimeException('boom after persist on named connection');
    }
}
