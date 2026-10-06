<?php

declare(strict_types=1);

namespace Chatom\Bench\Spaces\BenchB;

use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Eloquent model of the second bench space: the concern points it at the `chatom_benchb_members` table. */
final class Member extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'bench_b';

    protected string $chatomEntity = 'members';
}
