<?php

declare(strict_types=1);

namespace Acme\Threads\Internal\Repair;

use Chatom\Repair\Contracts\Projection;

/** The projections the threads package owns. */
enum ThreadsProjection: string implements Projection
{
    /** The reply-tree node of every message of a threaded channel: path, depth, root and reply counters follow from parent_id and position. */
    case Nodes = 'PRJ-ACME-THREADS-NODES';
}
