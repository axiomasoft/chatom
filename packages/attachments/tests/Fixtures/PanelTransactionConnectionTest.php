<?php

declare(strict_types=1);

use Chatom\Attachments\Models\Attachment;
use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;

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
