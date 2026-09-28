<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

class CrmSpaceChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'channels';
}

class CrmSpaceMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'members';
}

class CrmSpaceMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'messages';
}
