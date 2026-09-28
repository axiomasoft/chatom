<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

class ProbeChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'probe';

    protected string $chatomEntity = 'channels';
}

class ProbeMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'probe';

    protected string $chatomEntity = 'messages';
}

class SpacelessMessage extends Message
{
    use HasChatomSpace;
}
