<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Ops;

use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use RuntimeException;

final class AuthorizeTouch implements Stage
{
    public function handle(OperationContext $context): void
    {
        if ($context->actor()->id === 'intruder') {
            throw new RuntimeException('Not allowed to touch.');
        }
    }
}
