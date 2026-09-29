<?php

declare(strict_types=1);

use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final class ForumFirstPostBoomPipe implements Stage
{
    public function handle(OperationContext $context): void
    {
        throw new RuntimeException('first-post send failed mid-open');
    }
}
