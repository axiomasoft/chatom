<?php

declare(strict_types=1);

namespace Chatom\Errors\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Internal\Services\ErrorRegistry;
use RuntimeException;

/**
 * Base for every domain exception raised by the chatom core. Catch this to
 * handle any chatom failure; the HTTP-status mapping lives in the exception
 * handler, not on the exceptions themselves. Machine identity is `errorCode()`,
 * never the exception FQCN.
 */
abstract class ChatomException extends RuntimeException
{
    public function errorCode(): ErrorCode
    {
        return ErrorRegistry::code($this);
    }
}
