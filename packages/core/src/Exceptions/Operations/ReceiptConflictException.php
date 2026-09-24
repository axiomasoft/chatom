<?php

declare(strict_types=1);

namespace Chatom\Exceptions\Operations;

use Chatom\Enums\Operations\ReceiptCode;
use Chatom\Exceptions\ChatomException;

/**
 * The caller key already committed a different intent. Nothing was written.
 * HTTP status for this code belongs to a later item.
 */
final class ReceiptConflictException extends ChatomException
{
    public function __construct(public readonly ReceiptCode $receiptCode)
    {
        parent::__construct($receiptCode->value);
    }
}
