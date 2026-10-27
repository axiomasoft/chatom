<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Pipeline;

use Chatom\Broadcasting\Internal\Services\BroadcastWakeup;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

/** Legacy stage ID retained as an optional accelerator for already committed delivery rows. */
final readonly class PublishMessageCreated implements Stage
{
    public function __construct(private BroadcastWakeup $wakeup) {}

    public function handle(OperationContext $context): void
    {
        $this->wakeup->wake($context->space());
    }
}
