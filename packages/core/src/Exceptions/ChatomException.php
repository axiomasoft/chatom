<?php

declare(strict_types=1);

namespace Chatom\Exceptions;

use RuntimeException;

/**
 * Base for every domain exception raised by the chatom core. Catch this to
 * handle any chatom failure; the HTTP-status mapping lives in the exception
 * handler, not on the exceptions themselves.
 */
abstract class ChatomException extends RuntimeException {}
