<?php

declare(strict_types=1);

use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

/** A test stage that runs the race step a test sets, inside the operation it is contributed to. */
final class RaceForumHook implements Stage
{
    public static ?Closure $work = null;

    public function handle(OperationContext $context): void
    {
        if (self::$work instanceof Closure) {
            (self::$work)();
        }
    }
}
