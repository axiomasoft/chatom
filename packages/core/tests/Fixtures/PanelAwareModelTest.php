<?php

declare(strict_types=1);

use Chatom\Models\Channels\Channel;
use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Messages\Message;

class DemoChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'demo';

    protected string $chatomEntity = 'channels';
}

class DemoMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'demo';

    protected string $chatomEntity = 'messages';
}

class UlidPanelChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'ulidpanel';

    protected string $chatomEntity = 'channels';
}
