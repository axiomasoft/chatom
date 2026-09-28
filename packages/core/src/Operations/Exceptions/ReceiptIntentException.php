<?php

declare(strict_types=1);

namespace Chatom\Operations\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * The caller asked for a receipt that cannot be stored: an empty key part,
 * or a completion that is not `created` or `unchanged`. No row is written
 * when this is raised before the insert.
 */
final class ReceiptIntentException extends ChatomException {}
