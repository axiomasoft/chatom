<?php

declare(strict_types=1);

namespace Chatom\Bench\Spaces\BenchB;

use Chatom\Reactions\Models\Reaction as BaseReaction;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Eloquent model of the second bench space: the concern points it at the `chatom_benchb_reactions` table. */
final class Reaction extends BaseReaction
{
    use HasChatomSpace;

    protected string $chatomSpace = 'bench_b';

    protected string $chatomEntity = 'reactions';
}
