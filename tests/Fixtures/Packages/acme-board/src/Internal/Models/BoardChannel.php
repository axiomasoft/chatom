<?php

declare(strict_types=1);

namespace Acme\Board\Internal\Models;

use Chatom\Channels\Models\Channel;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** The channels table of the board space: the space maps its channels entity to this model, so every read and write lands in board_channels. */
final class BoardChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'board';

    protected string $chatomEntity = 'channels';
}
