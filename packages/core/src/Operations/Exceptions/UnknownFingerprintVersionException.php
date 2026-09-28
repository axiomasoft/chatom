<?php

declare(strict_types=1);

namespace Chatom\Operations\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * The caller presented a fingerprint version this deployment does not read.
 * Nothing is written. The version number stays off the message so diagnostics
 * cannot grow a label per rejected integer.
 */
final class UnknownFingerprintVersionException extends ChatomException
{
    public function __construct(public readonly int $version)
    {
        parent::__construct('Fingerprint version is not supported.');
    }
}
