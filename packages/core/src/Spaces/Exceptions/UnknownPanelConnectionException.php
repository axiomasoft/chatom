<?php

declare(strict_types=1);

namespace Chatom\Spaces\Exceptions;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;

/**
 * Raised when a panel names a database connection that is not declared in
 * `database.connections`. Fail closed before any atomic write (D06 / CH-005).
 */
final class UnknownPanelConnectionException extends InvalidConfigurationException {}
