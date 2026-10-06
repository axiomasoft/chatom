<?php

declare(strict_types=1);

namespace Chatom\Bench\Spaces\BenchB;

use Chatom\Messages\Models\Message as BaseMessage;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Eloquent model of the second bench space: the concern points it at the `chatom_benchb_messages` table. */
final class Message extends BaseMessage
{
    use HasChatomSpace;

    protected string $chatomSpace = 'bench_b';

    protected string $chatomEntity = 'messages';
}
