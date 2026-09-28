<?php

declare(strict_types=1);

namespace Chatom\Operations\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * The driver asked the caller to retry. Deadlock, serialization failure,
 * lock timeout and SQLite busy are not duplicate receipts.
 */
final class ReceiptContentionException extends ChatomException
{
    public function __construct(
        public readonly string $sqlstate,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function fromQuery(QueryException $exception): self
    {
        $sqlstate = (string) ($exception->errorInfo[0] ?? $exception->getCode());

        return new self(
            sqlstate: $sqlstate !== '' ? $sqlstate : 'unknown',
            message: 'Receipt attempt must be retried: '.$exception->getMessage(),
            previous: $exception,
        );
    }
}
