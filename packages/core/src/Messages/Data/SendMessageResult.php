<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Attributes\Api;
use Chatom\Operations\Enums\ReceiptCode;

#[Api(since: '1.0')]
final readonly class SendMessageResult
{
    public function __construct(public MessageView $message, public ReceiptCode $receipt) {}
}
