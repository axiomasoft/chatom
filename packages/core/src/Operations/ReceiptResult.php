<?php

declare(strict_types=1);

namespace Chatom\Operations;

use Chatom\Enums\Operations\ReceiptCode;
use Chatom\Models\Operations\OperationReceipt;
use Throwable;

/**
 * Typed outcome of one claim. Command orchestrators branch on the code.
 * The cause is set when a domain failure was recorded as `rolled_back`.
 */
final readonly class ReceiptResult
{
    public function __construct(
        public ReceiptCode $code,
        public ?OperationReceipt $receipt = null,
        public ?Throwable $cause = null,
    ) {}

    public function ranDomainWork(): bool
    {
        return $this->code === ReceiptCode::Created || $this->code === ReceiptCode::Unchanged;
    }
}
