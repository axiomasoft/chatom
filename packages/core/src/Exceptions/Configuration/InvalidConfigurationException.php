<?php

declare(strict_types=1);

namespace Chatom\Exceptions\Configuration;

use Chatom\Exceptions\ChatomException;

/**
 * Raised when configuration cannot be compiled into a runtime snapshot: unknown
 * core keys, missing FQCNs, invalid SQL identifiers, duplicate panel ids, or a
 * malformed pipeline/model/strategy map. Compilation never opens a database.
 */
class InvalidConfigurationException extends ChatomException {}
