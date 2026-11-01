<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

use Chatom\Operations\Enums\ReceiptCode;

/** Content-free evidence returned for owner durable recording; terminal response state is deliberately absent. */
final readonly class DestinationReceipt
{
    public function __construct(public string $key, public string $hash, public SourceReference $message, public ReceiptCode $receipt) {}
}
