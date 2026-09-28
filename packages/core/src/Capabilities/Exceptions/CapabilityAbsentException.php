<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Exceptions;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Errors\Exceptions\ChatomException;

/**
 * The compiled panel generation does not offer this optional capability.
 * Distinct from a query failure or a missing PHP class (P03.5 / P07.2).
 */
final class CapabilityAbsentException extends ChatomException
{
    public function __construct(
        public readonly Capability $capability,
        public readonly CapabilityState $state,
        string $message = '',
    ) {
        parent::__construct(
            $message !== '' ? $message : "Capability [{$capability->value}] is {$state->value}.",
        );
    }
}
