<?php

declare(strict_types=1);

use Chatom\Models\Channels\Channel;
use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Messages\Message;

class ProbeChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'probe';

    protected string $chatomEntity = 'channels';
}

class ProbeMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'probe';

    protected string $chatomEntity = 'messages';
}

class PanellessMessage extends Message
{
    use HasChatomPanel;
}
