<?php

declare(strict_types=1);

namespace Acme\Board\Internal\Models;

use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** The messages table of the board space: the space maps its messages entity to this model, so every read and write lands in board_messages. */
final class BoardMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'board';

    protected string $chatomEntity = 'messages';
}
