<?php

declare(strict_types=1);

namespace Chatom\Repair\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * Apply refused before mutation (wrong space, verify-only, digest, identity).
 */
final class RepairRefusedException extends ChatomException {}
