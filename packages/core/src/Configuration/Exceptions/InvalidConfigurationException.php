<?php

declare(strict_types=1);

namespace Chatom\Configuration\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised when configuration cannot be compiled into a runtime snapshot: unknown
 * core keys, missing FQCNs, invalid SQL identifiers, duplicate space ids, or a
 * malformed pipeline/model/strategy map. Compilation never opens a database.
 */
class InvalidConfigurationException extends ChatomException {}
