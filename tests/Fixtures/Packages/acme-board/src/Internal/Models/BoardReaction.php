<?php

declare(strict_types=1);

namespace Acme\Board\Internal\Models;

use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** The reactions table of the board space: the space maps its reactions entity to this model, so every read and write lands in board_reactions. */
final class BoardReaction extends Reaction
{
    use HasChatomSpace;

    protected string $chatomSpace = 'board';

    protected string $chatomEntity = 'reactions';
}
