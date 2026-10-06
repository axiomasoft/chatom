<?php

declare(strict_types=1);

namespace Chatom\Bench\Spaces\BenchB;

use Chatom\Channels\Models\Channel as BaseChannel;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Eloquent model of the second bench space: the concern points it at the `chatom_benchb_channels` table. */
final class Channel extends BaseChannel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'bench_b';

    protected string $chatomEntity = 'channels';
}
