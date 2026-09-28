<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

class DemoChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'demo';

    protected string $chatomEntity = 'channels';
}

class DemoMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'demo';

    protected string $chatomEntity = 'messages';
}

class UlidSpaceChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'ulidspace';

    protected string $chatomEntity = 'channels';
}
