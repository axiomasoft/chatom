<?php

declare(strict_types=1);

namespace Chatom\Spaces\Exceptions;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;

/**
 * Raised when two panel ids resolve to the same physical tables without an
 * explicit alias. Shared isolation is unsupported (D06); name the second id as
 * `aliasOf($target)` or give it dedicated tables.
 */
final class SharedStorageException extends InvalidConfigurationException {}
