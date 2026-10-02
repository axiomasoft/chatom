<?php

declare(strict_types=1);

namespace Chatom\Documents\Enums;

use Chatom\Attributes\Spi;

/** How a node refers to the consumer's own source object. */
#[Spi(kind: Spi::CALL, since: '1.0')]
enum ReferencePolicy: string
{
    /** A self-contained frozen copy of the source travels in the node. */
    case Snapshot = 'snapshot';

    /** A live pointer to the consumer's model is kept; render reads through. */
    case Reference = 'reference';

    /** Both a frozen snapshot and a live pointer are kept. */
    case Both = 'both';
}
