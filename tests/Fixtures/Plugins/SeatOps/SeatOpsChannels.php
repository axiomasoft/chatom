<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\SeatOps;

use Illuminate\Support\Facades\DB;

/** The plugin's repository: the only place that knows the SQL of its locks. */
final class SeatOpsChannels
{
    /** Lock the channel row of the default space, as committed now; false when it is gone. */
    public function lock(string $connection, string $channelId): bool
    {
        return DB::connection($connection)->table('chatom_channels')->where('id', $channelId)->lockForUpdate()->first() !== null;
    }
}
