<?php

declare(strict_types=1);

namespace Chatom\Operations;

use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Operations\ReceiptCode;
use Chatom\Models\Messages\Message;

/**
 * The explicit send outcome. `created` ran the write path. `replayed` loaded
 * the committed message and did not. Conflict is thrown, not returned.
 */
final readonly class SendMessageResult
{
    public function __construct(
        public Message $message,
        public ReceiptCode $code,
        public SendMessageData $data,
    ) {}
}
