<?php

declare(strict_types=1);

namespace Chatom\Messages\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised when a composed send pipeline omits or reorders a mandatory stage
 * (validation, authorization, persistence). Checked before the transaction opens.
 */
final class InvalidPipelineException extends ChatomException {}
