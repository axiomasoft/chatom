<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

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
