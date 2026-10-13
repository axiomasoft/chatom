<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Spaces\Bound;

use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Per-space members model of the "beta" fixture space (feasibility D10): the generated-subclass shape of chatom:make-space. */
final class BetaMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'beta';

    protected string $chatomEntity = 'members';
}
