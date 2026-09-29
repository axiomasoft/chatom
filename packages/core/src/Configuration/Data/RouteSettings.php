<?php

declare(strict_types=1);

namespace Chatom\Configuration\Data;

use Chatom\Attributes\Spi;

/** Compiled route-group settings shared with companion route files. */
#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class RouteSettings
{
    /** @param list<string> $middleware */
    public function __construct(
        public string $prefix,
        public array $middleware,
    ) {}
}
