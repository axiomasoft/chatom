<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests\Implementers\Models;

use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

final class TwoMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'acme_two';

    protected string $chatomEntity = 'members';
}
