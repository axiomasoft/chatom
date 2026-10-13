<?php

declare(strict_types=1);

namespace App\Chatom\Pipes;

use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final class RejectBlankComment implements Stage
{
    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof MessagePipeData);

        if (trim($data->body()) === 'BLOCKED') {
            throw new MessageRejectedException(reason: RejectionCode::BlockedContent);
        }

    }
}
