<?php

declare(strict_types=1);

use Chatom\Models\Channels\Channel;
use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;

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
