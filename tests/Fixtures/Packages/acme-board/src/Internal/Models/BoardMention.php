<?php

declare(strict_types=1);

namespace Acme\Board\Internal\Models;

use Chatom\Mentions\Models\Mention;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** The mentions table of the board space: the space maps its mentions entity to this model, so every read and write lands in board_mentions. */
final class BoardMention extends Mention
{
    use HasChatomSpace;

    protected string $chatomSpace = 'board';

    protected string $chatomEntity = 'mentions';
}
