<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Data;

use AgenTools\Chatom\Nodes\Shape;

/** Local commit-time routing configuration, not an AgenTools API DTO. */
final readonly class IncomingTarget
{
    public function __construct(public string $assistant, public string $policyRevision)
    {
        Shape::id($assistant);
        Shape::id($policyRevision);
    }
}
