<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Tests\Fixtures;

use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final class SignalRejectSendStage implements Stage
{
    public function handle(OperationContext $context): void
    {
        throw new MessageRejectedException(reason: RejectionCode::BlockedContent);
    }
}
