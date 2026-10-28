<?php

declare(strict_types=1);

namespace Chatom\Repair\Data;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use InvalidArgumentException;

/** Declarative identity. The registrar supplies the owner; compilation never constructs the handler. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class RebuilderDefinition
{
    /** @param class-string<ProjectionRebuilder> $handler */
    public function __construct(
        public string $projection,
        public string $handler,
    ) {
        if ($projection === '' || trim($projection) !== $projection || strlen($projection) > 255) {
            throw new InvalidArgumentException('CONTRIBUTION_IDENTITY_INVALID');
        }
    }
}
