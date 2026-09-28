<?php

declare(strict_types=1);

namespace Chatom\Events\Enums;

/**
 * How a wire family is recovered. Viewer projections are not domain facts.
 */
enum EventKind: string
{
    case DomainFact = 'domain_fact';
    case ViewerProjection = 'viewer_projection';
    case Ephemeral = 'ephemeral';
    case InProcess = 'in_process';
}
