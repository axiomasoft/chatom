<?php

declare(strict_types=1);

namespace Chatom\Events\Exceptions;

use InvalidArgumentException;

/**
 * A wire key that is not in the registry. Callers ignore additive unknowns.
 */
final class UnknownEventException extends InvalidArgumentException
{
    public function __construct(string $wireKey)
    {
        parent::__construct("Unknown chatom event [{$wireKey}].");
    }
}
