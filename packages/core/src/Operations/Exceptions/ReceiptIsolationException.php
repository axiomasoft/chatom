<?php

declare(strict_types=1);

namespace Chatom\Operations\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * PostgreSQL isolation is explicit. SQLite has no equivalent session proof,
 * and a level cannot be changed after the caller has already opened the transaction.
 */
final class ReceiptIsolationException extends ChatomException {}
