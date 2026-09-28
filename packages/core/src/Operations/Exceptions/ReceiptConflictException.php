<?php

declare(strict_types=1);

namespace Chatom\Operations\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Operations\Enums\ReceiptCode;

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
