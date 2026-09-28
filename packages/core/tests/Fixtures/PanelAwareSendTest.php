<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

class CrmPanelChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'crm';

    protected string $chatomEntity = 'channels';
}

class CrmPanelMember extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'crm';

    protected string $chatomEntity = 'members';
}

class CrmPanelMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'crm';

    protected string $chatomEntity = 'messages';
}
