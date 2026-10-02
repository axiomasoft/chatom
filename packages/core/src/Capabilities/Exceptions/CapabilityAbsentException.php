<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Exceptions;

use Chatom\Attributes\Api;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;

/**
 * The compiled space generation does not offer this optional capability.
 * Distinct from a query failure or a missing PHP class (P03.5 / P07.2).
 */
#[Api(since: '1.0')]
final class CapabilityAbsentException extends ChatomException
{
    public function __construct(
        public readonly Capability|string $capability,
        public readonly CapabilityState $state,
        string $message = '',
    ) {
        parent::__construct(
            ErrorCode::CapabilityAbsent->value,
            ErrorCode::CapabilityAbsent->category(),
            $message !== '' ? $message : 'Capability ['.$this->id($capability)."] is {$state->value}.",
            ['capability' => $this->id($capability), 'state' => $state->value],
        );
    }

    private function id(Capability|string $capability): string
    {
        return $capability instanceof Capability ? $capability->value : $capability;
    }
}
