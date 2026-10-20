<?php

declare(strict_types=1);

namespace Acme\Board\Internal\Models;

use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** The members table of the board space: the space maps its members entity to this model, so every read and write lands in board_members. */
final class BoardMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'board';

    protected string $chatomEntity = 'members';
}
