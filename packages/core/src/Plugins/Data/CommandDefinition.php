<?php

declare(strict_types=1);

namespace Chatom\Plugins\Data;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Declarative identity. The registrar supplies the owner; compilation never constructs the handler. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class CommandDefinition
{
    /** @param class-string<Command> $handler */
    public function __construct(
        public string $name,
        public string $handler,
    ) {
        if ($name === '' || trim($name) !== $name || strlen($name) > 255) {
            throw new InvalidArgumentException('CONTRIBUTION_IDENTITY_INVALID');
        }
    }
}
