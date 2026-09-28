<?php

declare(strict_types=1);

namespace Chatom\Spaces\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised when an atomic write would use a different physical connection than
 * the space storage identity that opened the transaction. Never silently fall
 * back to the application default (CH-005).
 */
final class MixedConnectionException extends ChatomException {}
