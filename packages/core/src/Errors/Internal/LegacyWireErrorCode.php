<?php

declare(strict_types=1);

namespace Chatom\Errors\Internal;

use Packman\Attributes\Internal;
use Packman\Errors\Contracts\ErrorCode;

/** Wraps legacy or companion wire codes not yet registered as ChatomErrorCode cases. */
#[Internal('Temporary adapter bridging unmigrated companion plugin wire codes into CodedException.')]
final readonly class LegacyWireErrorCode implements ErrorCode
{
    public function __construct(private string $value) {}

    public function value(): string
    {
        return $this->value;
    }
}
