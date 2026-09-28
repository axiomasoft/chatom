<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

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
