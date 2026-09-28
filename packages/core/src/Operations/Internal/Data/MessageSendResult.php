<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Data;

use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Enums\ReceiptCode;

/**
 * The explicit send outcome. `created` ran the write path. `replayed` loaded
 * the committed message and did not. Conflict is thrown, not returned.
 */
final readonly class MessageSendResult
{
    public function __construct(
        public Message $message,
        public ReceiptCode $code,
        public SendMessageInput $data,
    ) {}
}
