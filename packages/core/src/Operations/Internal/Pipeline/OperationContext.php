<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Actors\Contracts\Chatable;

/**
 * Immutable facts for one mutating operation (D07). Nested sends get a new
 * instance. Never holds Request, Container, query builders or live connections.
 */
final readonly class OperationContext
{
    /**
     * @param  array<string, bool>  $capabilities
     */
    public function __construct(
        public string $operationId,
        public string $panelId,
        public string $connection,
        public Chatable $actor,
        public string $channelId,
        public array $capabilities = [],
    ) {}
}
