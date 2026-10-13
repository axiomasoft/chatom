<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\SeatOps;

use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

/** The write of seat-ops.post: nothing to store, the decision is the subject of the tests. */
final class PersistSeatPost implements Stage
{
    public function handle(OperationContext $context): void
    {
        $context->markUnchanged();
    }
}
