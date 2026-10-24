<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal;

use Illuminate\Support\Facades\DB;

/** Source probe: a bounded aggregate over a feature-owned metric table, the shape of a registered owner seam. Never executed. */
final class StreamAggregateProbe
{
    public function sumOwnedMetric(): int
    {
        return (int) DB::table('chatom_forum_message_vote_stats')->sum('score');
    }

    public function unlisted(): int
    {
        return (int) DB::table('chatom_forum_message_vote_stats')->count();
    }
}
