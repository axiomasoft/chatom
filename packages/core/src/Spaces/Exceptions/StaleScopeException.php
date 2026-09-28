<?php

declare(strict_types=1);

namespace Chatom\Spaces\Exceptions;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;

/**
 * Raised when a queued/event scope was serialized against a different compiled
 * definition generation than the worker now holds. Fail closed; never infer
 * space or actor from ambient request/container state (P03.4).
 */
final class StaleScopeException extends InvalidConfigurationException {}
